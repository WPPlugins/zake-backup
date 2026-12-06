jQuery(function ($) {
	var jobId = null;

	function post(action, data) {
		return $.post(ZakeBackup.ajax, $.extend({
			action: action,
			nonce: ZakeBackup.nonce,
			job_id: jobId
		}, data || {}));
	}

	function status(text, pct) {
		$('#zake-status').text(text);
		$('#zake-bar-fill').css('width', pct + '%');
	}

	function fail(msg) {
		$('#zake-status').html((ZakeBackup.i18n.error || 'Error: ') + msg);
		$('#zake-start').prop('disabled', false).text((ZakeBackup.i18n.retry || 'Retry'));
	}

	function dumpDb() {
		post('zake_backup_db').done(function (r) {
			if (!r.success) return fail(r.data);
			if (r.data.done) {
				status((ZakeBackup.i18n.db_done || 'Database exported. Scanning files…'), 40);
				scanFiles();
			} else {
				status((ZakeBackup.i18n.exporting || 'Exporting database…') + ' ' + r.data.table_num + '/' + r.data.total, 10 + r.data.progress * 0.3);
				dumpDb();
			}
		}).fail(function () { fail((ZakeBackup.i18n.network_error || 'Network error')); });
	}

	function scanFiles() {
		post('zake_backup_scan').done(function (r) {
			if (!r.success) return fail(r.data);
			status((ZakeBackup.i18n.compressing || 'Compressing files…') + ' ' + r.data.total_files, 45);
			zipFiles();
		}).fail(function () { fail((ZakeBackup.i18n.network_error || 'Network error')); });
	}

	function zipFiles() {
		post('zake_backup_zip').done(function (r) {
			if (!r.success) return fail(r.data);
			if (r.data.done) {
				status((ZakeBackup.i18n.done || 'Done!') + ' ' + r.data.file + ' (' + r.data.size + ')', 100);
				setTimeout(function () { location.reload(); }, 2000);
			} else {
				status((ZakeBackup.i18n.compressing || 'Compressing files…') + ' ' + r.data.progress + '%', 45 + r.data.progress * 0.55);
				zipFiles();
			}
		}).fail(function () { fail((ZakeBackup.i18n.network_error || 'Network error')); });
	}

	$('#zake-start').on('click', function () {
		$(this).prop('disabled', true).text((ZakeBackup.i18n.in_progress || 'Backup in progress…'));
		$('#zake-progress').show();
		status((ZakeBackup.i18n.initializing || 'Initializing…'), 5);
		post('zake_backup_start').done(function (r) {
			if (!r.success) return fail(r.data);
			jobId = r.data.job_id;
			status('Export de la base de données (' + r.data.total_tables + ' tables)…', 10);
			dumpDb();
		}).fail(function () { fail((ZakeBackup.i18n.start_error || 'Could not start backup')); });
	});

	$('.zake-delete').on('click', function () {
		if (!confirm((ZakeBackup.i18n.confirm_delete || 'Permanently delete this backup?'))) return;
		var $row = $(this).closest('tr');
		$.post(ZakeBackup.ajax, {
			action: 'zake_backup_delete',
			nonce: ZakeBackup.nonce,
			file: $(this).data('file')
		}).done(function () { $row.fadeOut(); });
	});
});
