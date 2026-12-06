<?php
/**
 * Cœur du système de backup : export BDD + fichiers, en étapes AJAX chunkées.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Zake_Backup_Core {

	const CHUNK_ROWS = 500;   // lignes SQL par requête AJAX
	const CHUNK_FILES = 200;  // fichiers par requête AJAX

	/**
	 * Dossier de stockage des backups.
	 */
	public static function backup_dir() {
		$upload = wp_upload_dir();
		$dir    = $upload['basedir'] . '/zake-backups';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			// Protection du dossier.
			file_put_contents( $dir . '/index.php', '<?php // Silence' );
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all" );
		}
		return $dir;
	}

	public static function backup_url() {
		$upload = wp_upload_dir();
		return $upload['baseurl'] . '/zake-backups';
	}

	/**
	 * Liste des backups existants.
	 */
	public static function list_backups() {
		$dir     = self::backup_dir();
		$backups = array();
		foreach ( glob( $dir . '/*.zip' ) as $zip ) {
			$backups[] = array(
				'file' => basename( $zip ),
				'size' => size_format( filesize( $zip ), 2 ),
				'date' => date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), filemtime( $zip ) ),
				'url'  => self::backup_url() . '/' . basename( $zip ),
			);
		}
		usort( $backups, function( $a, $b ) {
			return strcmp( $b['file'], $a['file'] );
		} );
		return $backups;
	}

	/**
	 * Étape 1 : initialise un backup — retourne un job_id et la liste des tables.
	 */
	public static function start_job() {
		global $wpdb;

		$job_id = 'zake-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 32, false, false );
		$dir    = self::backup_dir();
		$tables = $wpdb->get_col( 'SHOW TABLES' );

		$state = array(
			'job_id'       => $job_id,
			'tables'       => $tables,
			'table_index'  => 0,
			'row_offset'   => 0,
			'file_list'    => array(),
			'file_index'   => 0,
			'files_done'   => false,
			'sql_file'     => $dir . '/' . $job_id . '.sql',
			'zip_file'     => $dir . '/' . $job_id . '.zip',
			'started'      => time(),
		);

		// En-tête SQL.
		$header  = '-- Zake Backup SQL Dump' . "\n";
		$header .= '-- ' . home_url() . ' — ' . gmdate( 'c' ) . "\n\n";
		$header .= "SET NAMES utf8mb4;\nSET foreign_key_checks = 0;\nSET sql_mode = '';\n\n";
		file_put_contents( $state['sql_file'], $header );

		self::save_state( $job_id, $state );

		return array(
			'job_id'      => $job_id,
			'total_tables' => count( $tables ),
		);
	}

	private static function state_path( $job_id ) {
		return self::backup_dir() . '/' . $job_id . '.state.json';
	}

	public static function save_state( $job_id, $state ) {
		file_put_contents( self::state_path( $job_id ), wp_json_encode( $state ) );
	}

	public static function load_state( $job_id ) {
		$path = self::state_path( $job_id );
		if ( ! file_exists( $path ) ) {
			return false;
		}
		return json_decode( file_get_contents( $path ), true );
	}

	/**
	 * Étape 2 : exporte la BDD par morceaux (une table ou un chunk de lignes par appel).
	 */
	public static function dump_db_step( $job_id ) {
		global $wpdb;
		$state = self::load_state( $job_id );
		if ( ! $state ) {
			return new WP_Error( 'no_job', __( 'Backup job not found', 'zake-backup' ) );
		}

		$tables = $state['tables'];
		$total  = count( $tables );

		if ( $state['table_index'] >= $total ) {
			return array( 'done' => true, 'progress' => 100 );
		}

		$table  = $tables[ $state['table_index'] ];
		$offset = $state['row_offset'];
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming append requis pour l'export SQL (WP_Filesystem ne supporte pas l'ajout).
		$fh     = fopen( $state['sql_file'], 'a' );

		// Nouvelle table : écrire le DROP + CREATE.
		if ( 0 === $offset ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append requis pour l'export SQL.
			fwrite( $fh, "\n-- Table: `{$table}`\n" );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append requis pour l'export SQL.
			fwrite( $fh, "DROP TABLE IF EXISTS `{$table}`;\n" );
			$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append requis pour l'export SQL.
			fwrite( $fh, $create[1] . ";\n\n" );
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM `{$table}` LIMIT %d OFFSET %d", self::CHUNK_ROWS, $offset ),
			ARRAY_N
		);

		foreach ( $rows as $row ) {
			$values = array_map( function( $v ) use ( $wpdb ) {
				if ( null === $v ) {
					return 'NULL';
				}
				return "'" . esc_sql( $v ) . "'";
			}, $row );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append requis pour l'export SQL.
			fwrite( $fh, "INSERT INTO `{$table}` VALUES (" . implode( ',', $values ) . ");\n" );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming export SQL.
		fclose( $fh );

		if ( count( $rows ) < self::CHUNK_ROWS ) {
			// Table terminée.
			$state['table_index']++;
			$state['row_offset'] = 0;
		} else {
			$state['row_offset'] += self::CHUNK_ROWS;
		}

		self::save_state( $job_id, $state );

		return array(
			'done'       => $state['table_index'] >= $total,
			'progress'   => round( min( $state['table_index'], $total ) / max( $total, 1 ) * 100 ),
			'table'      => $table,
			'table_num'  => min( $state['table_index'] + 1, $total ),
			'total'      => $total,
		);
	}

	/**
	 * Étape 3 : prépare la liste des fichiers à zipper.
	 */
	public static function scan_files_step( $job_id ) {
		$state = self::load_state( $job_id );
		if ( ! $state ) {
			return new WP_Error( 'no_job', __( 'Backup job not found', 'zake-backup' ) );
		}

		// Racines à scanner : ABSPATH plus les emplacements configurés
		// potentiellement hors de la racine WordPress (content, plugins, uploads).
		$uploads  = wp_upload_dir();
		$abs_real = realpath( ABSPATH );
		$roots    = array( $abs_real ? $abs_real : ABSPATH );
		foreach ( array( WP_CONTENT_DIR, WP_PLUGIN_DIR, $uploads['basedir'] ) as $extra ) {
			$real = realpath( $extra );
			if ( ! $real || ! is_dir( $real ) ) {
				continue;
			}
			$inside = false;
			foreach ( $roots as $r ) {
				if ( 0 === strpos( $real, trailingslashit( $r ) ) || $real === $r ) {
					$inside = true;
					break;
				}
			}
			if ( ! $inside ) {
				$roots[] = $real;
			}
		}

		$excluded = array(
			realpath( self::backup_dir() ),
			realpath( WP_CONTENT_DIR . '/cache' ),
			realpath( WP_CONTENT_DIR . '/upgrade' ),
		);

		$files = array();
		foreach ( $roots as $root ) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY
			);

			foreach ( $iterator as $file ) {
				$path = $file->getRealPath();
				if ( ! $path ) {
					continue;
				}
				foreach ( $excluded as $ex ) {
					if ( $ex && 0 === strpos( $path, $ex ) ) {
						continue 2;
					}
				}
				$files[] = $path;
			}
		}
		$files = array_values( array_unique( $files ) );

		$state['file_list']  = $files;
		$state['file_index'] = 0;
		self::save_state( $job_id, $state );

		return array( 'total_files' => count( $files ) );
	}

	/**
	 * Étape 4 : ajoute les fichiers au ZIP par chunks.
	 */
	public static function zip_files_step( $job_id ) {
		$state = self::load_state( $job_id );
		if ( ! $state ) {
			return new WP_Error( 'no_job', __( 'Backup job not found', 'zake-backup' ) );
		}

		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip', __( 'The PHP ZipArchive extension is required.', 'zake-backup' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $state['zip_file'], ZipArchive::CREATE ) ) {
			return new WP_Error( 'zip_open', __( 'Could not create the ZIP archive.', 'zake-backup' ) );
		}

		$files = $state['file_list'];
		$total = count( $files );
		$end   = min( $state['file_index'] + self::CHUNK_FILES, $total );

		$abs_real = realpath( ABSPATH );
		$prefixes = array_filter( array_unique( array( $abs_real, ABSPATH ) ) );
		for ( $i = $state['file_index']; $i < $end; $i++ ) {
			$local = null;
			foreach ( $prefixes as $pre ) {
				$pre = rtrim( $pre, '/' ) . '/';
				if ( 0 === strpos( $files[ $i ], $pre ) ) {
					$local = substr( $files[ $i ], strlen( $pre ) );
					break;
				}
			}
			if ( null === $local ) {
				// Fichier hors racine WP (content/uploads déplacés) : chemin préfixé wp-content.
				$content_real  = realpath( WP_CONTENT_DIR );
				$content_pre   = $content_real ? rtrim( $content_real, '/' ) . '/' : null;
				$uploads       = wp_upload_dir();
				$up_real       = realpath( $uploads['basedir'] );
				$up_pre        = $up_real ? rtrim( $up_real, '/' ) . '/' : null;
				if ( $content_pre && 0 === strpos( $files[ $i ], $content_pre ) ) {
					$local = 'wp-content/' . substr( $files[ $i ], strlen( $content_pre ) );
				} elseif ( $up_pre && 0 === strpos( $files[ $i ], $up_pre ) ) {
					$local = 'uploads/' . substr( $files[ $i ], strlen( $up_pre ) );
				} else {
					$local = 'external/' . basename( $files[ $i ] );
				}
			}
			$zip->addFile( $files[ $i ], ltrim( $local, '/' ) );
		}

		// Dernier chunk : ajouter le dump SQL dans l'archive.
		if ( $end >= $total && file_exists( $state['sql_file'] ) ) {
			$zip->addFile( $state['sql_file'], 'database.sql' );
			$zip->addFromString( 'backup-info.json', wp_json_encode( array(
				'plugin'  => 'zake-backup',
				'version' => ZAKE_BACKUP_VERSION,
				'url'     => home_url(),
				'date'    => gmdate( 'c' ),
				'wp'      => get_bloginfo( 'version' ),
			) ) );
		}

		$zip->close();

		$state['file_index'] = $end;
		self::save_state( $job_id, $state );

		$done = $end >= $total;
		if ( $done ) {
			// Nettoyage : sql + state.
			wp_delete_file( $state['sql_file'] );
			wp_delete_file( self::state_path( $job_id ) );
		}

		return array(
			'done'     => $done,
			'progress' => round( $end / max( $total, 1 ) * 100 ),
			'file'     => basename( $state['zip_file'] ),
			'url'      => self::backup_url() . '/' . basename( $state['zip_file'] ),
			'size'     => $done ? size_format( filesize( $state['zip_file'] ), 2 ) : null,
		);
	}

	/**
	 * La version gratuite retourne false ici — la Pro surcharge via filtre.
	 */
	public static function is_pro() {
		return apply_filters( 'zake_backup_is_pro', false );
	}

	/**
	 * Supprime un backup.
	 */
	public static function delete_backup( $file ) {
		$file = basename( $file ); // anti path-traversal
		$path = self::backup_dir() . '/' . $file;
		if ( file_exists( $path ) && '.zip' === substr( $file, -4 ) ) {
			return wp_delete_file( $path );
		}
		return false;
	}
}
