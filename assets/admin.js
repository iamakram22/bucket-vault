/* global bucketVault */
(function () {
	'use strict';

	var cfg = window.bucketVault;
	if (!cfg) {
		return;
	}

	function $(id) {
		return document.getElementById(id);
	}

	function esc(value) {
		return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[c];
		});
	}

	function fmtSize(n) {
		n = Number(n) || 0;
		var units = ['B', 'KB', 'MB', 'GB', 'TB'];
		var i = 0;
		while (n >= 1024 && i < units.length - 1) {
			n = n / 1024;
			i++;
		}
		return (i ? n.toFixed(1) : n) + ' ' + units[i];
	}

	function fmtDate(seconds) {
		if (!seconds) {
			return '—';
		}
		return new Date(seconds * 1000).toLocaleString();
	}

	function show(el, visible) {
		if (el) {
			el.hidden = !visible;
		}
	}

	function post(action, data) {
		var params = new URLSearchParams(Object.assign({ action: action, nonce: cfg.nonce }, data || {}));
		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: params
		}).then(function (response) {
			return response.json().catch(function () {
				return { success: false, data: { message: 'Unexpected server response.' } };
			});
		});
	}

	/* ---------- settings: provider toggle ---------- */

	var provider = $('bv-provider');
	if (provider) {
		var toggleProvider = function () {
			var r2 = $('bv-r2-fields');
			var s3 = $('bv-s3-fields');
			if (r2) {
				r2.style.display = provider.value === 'r2' ? '' : 'none';
			}
			if (s3) {
				s3.style.display = provider.value === 's3' ? '' : 'none';
			}
		};
		provider.addEventListener('change', toggleProvider);
		toggleProvider();
	}

	/* ---------- settings: test connection ---------- */

	var testButton = $('bv-test-connection');
	if (testButton) {
		testButton.addEventListener('click', function () {
			var result = $('bv-test-result');
			result.textContent = 'Testing…';
			result.className = 'bv-inline-result';
			testButton.disabled = true;
			post('bucket_vault_test_connection').then(function (response) {
				testButton.disabled = false;
				result.textContent = (response.data && response.data.message) || '';
				result.className = 'bv-inline-result ' + (response.success ? 'ok' : 'err');
			});
		});
	}

	/* ---------- backup status ---------- */

	function setStatus(kind, text, state) {
		var pill = $('bv-status-pill');
		if (pill) {
			pill.className = 'bv-pill bv-pill-' + (kind === 'success' ? 'ok' : kind === 'failed' ? 'err' : 'run');
			pill.textContent = kind;
		}
		if (text && $('bv-status')) {
			$('bv-status').textContent = text;
		}
		if ($('bv-status-meta')) {
			$('bv-status-meta').textContent = metaText(state);
		}
		var logLink = $('bv-view-log');
		if (logLink && state && state.log_file) {
			logLink.href = 'admin.php?page=bucket-vault&tab=logs&log=' + encodeURIComponent(state.log_file);
		}
	}

	function metaText(state) {
		if (!state) {
			return '';
		}
		var parts = [];
		if (state.finished_at) {
			parts.push(fmtDate(state.finished_at));
		}
		if (state.filename) {
			parts.push(state.filename);
		}
		if (state.size) {
			parts.push(fmtSize(state.size));
		}
		return parts.join(' · ');
	}

	var backupButton = $('bv-backup-now');
	if (backupButton) {
		backupButton.addEventListener('click', function () {
			backupButton.disabled = true;
			setStatus('running', 'Backup running… this can take a while.');
			post('bucket_vault_backup_now').then(function (response) {
				backupButton.disabled = false;
				var state = response.data && response.data.state;
				setStatus(
					response.success ? 'success' : 'failed',
					(response.data && response.data.message) || (response.success ? 'Backup finished.' : 'Backup failed.'),
					state
				);
				loadBackups(true);
			});
		});
	}

	/* ---------- backups table ---------- */

	var tbody = document.querySelector('#bv-backups-table tbody');

	function updateCacheNote(data) {
		var note = $('bv-cache-note');
		if (!note) {
			return;
		}
		if (data.warning) {
			note.textContent = 'R2: ' + data.warning;
			return;
		}
		if (!data.remote_fetched_at) {
			note.textContent = 'Local copies live on this server. R2 is not configured.';
			return;
		}
		var minutes = Math.max(0, Math.round((Date.now() / 1000 - data.remote_fetched_at) / 60));
		note.textContent = minutes < 1 ? 'R2 list updated just now.' : 'R2 list cached · updated ' + minutes + ' min ago.';
	}

	function rowHtml(b) {
		var where = (b.local ? '<span class="bv-badge bv-badge-local">Local</span> ' : '') +
			(b.remote ? '<span class="bv-badge bv-badge-remote">R2</span>' : '');
		var size = fmtSize(b.local ? b.local.size : (b.remote && b.remote.size));
		var date = b.local ? fmtDate(b.local.mtime) : fmtDate(Date.parse(b.remote.last_modified) / 1000);

		var restore = '<button type="button" class="button button-small" data-act="restore" data-name="' + esc(b.name) +
			'" data-source="' + (b.local ? 'local' : 'remote') + '" data-key="' + esc(b.remote ? b.remote.key : '') + '">Restore</button>';

		var items = '';
		if (b.local) {
			items += '<a class="bv-menu-item" href="' + esc(b.local.url) + '">Download local copy</a>';
		}
		if (b.remote) {
			items += '<a class="bv-menu-item" href="' + esc(b.remote.download_url) + '" target="_blank" rel="noopener">Download from R2</a>';
		}
		if (b.local && !b.remote) {
			items += '<button type="button" class="bv-menu-item" data-act="upload" data-name="' + esc(b.name) + '">Upload to R2</button>';
		}
		if (b.local || b.remote) {
			items += '<div class="bv-menu-sep"></div>';
		}
		if (b.local) {
			items += '<button type="button" class="bv-menu-item is-danger" data-act="del-local" data-name="' + esc(b.name) + '">Delete local copy</button>';
		}
		if (b.remote) {
			items += '<button type="button" class="bv-menu-item is-danger" data-act="del-remote" data-name="' + esc(b.name) + '" data-key="' + esc(b.remote.key) + '">Delete R2 copy</button>';
		}

		var menu = '<div class="bv-menu">' +
			'<button type="button" class="button button-small bv-menu-toggle" data-bv-menu aria-haspopup="true" aria-label="Backup actions">⋯</button>' +
			'<div class="bv-menu-list">' + items + '</div></div>';

		return '<tr><td><strong>' + esc(b.name) + '</strong></td><td>' + where + '</td><td>' + esc(size) +
			'</td><td>' + esc(date) + '</td><td class="bv-col-actions">' + restore + menu + '</td></tr>';
	}

	function renderBackups(data) {
		var rows = data.backups || [];
		var html = '';
		if (data.warning) {
			html += '<tr><td colspan="5"><div class="bv-notice bv-notice-warn">' + esc(data.warning) + '</div></td></tr>';
		}
		if (!rows.length) {
			html += '<tr><td colspan="5" class="bv-muted">No backups yet. Run "Backup now" to create one.</td></tr>';
		}
		rows.forEach(function (b) {
			html += rowHtml(b);
		});
		tbody.innerHTML = html;
		updateCacheNote(data);
	}

	function loadBackups(refresh) {
		if (!tbody) {
			return Promise.resolve();
		}
		if (!refresh) {
			tbody.innerHTML = '<tr><td colspan="5" class="bv-loading"><span class="spinner is-active"></span> Loading…</td></tr>';
		}
		return post('bucket_vault_list_backups', refresh ? { refresh: 1 } : {}).then(function (response) {
			if (!response.success) {
				tbody.innerHTML = '<tr><td colspan="5">' + esc((response.data && response.data.message) || 'Could not load backups.') + '</td></tr>';
				return;
			}
			renderBackups(response.data);
		});
	}

	if (tbody) {
		tbody.addEventListener('click', function (event) {
			var item = event.target.closest('[data-act]');
			if (item) {
				onRowAction(item);
			}
		});
	}

	document.addEventListener('click', function (event) {
		var toggle = event.target.closest('[data-bv-menu]');
		var current = toggle ? toggle.closest('.bv-menu') : null;
		Array.prototype.forEach.call(document.querySelectorAll('.bv-menu.open'), function (menu) {
			if (menu !== current) {
				menu.classList.remove('open');
			}
		});
		if (current) {
			current.classList.toggle('open');
			if (current.classList.contains('open')) {
				var list = current.querySelector('.bv-menu-list');
				if (list) {
					var rect = list.getBoundingClientRect();
					current.classList.toggle('bv-menu-up', rect.bottom > window.innerHeight - 8);
				}
			}
			event.preventDefault();
		}
	});

	function onRowAction(button) {
		var act = button.getAttribute('data-act');
		var name = button.getAttribute('data-name');
		var key = button.getAttribute('data-key') || '';

		if (act === 'restore') {
			openRestore(name, button.getAttribute('data-source'), key);
			return;
		}

		if (act === 'upload') {
			if (!window.confirm('Upload ' + name + ' to R2?')) {
				return;
			}
			button.disabled = true;
			button.textContent = 'Uploading…';
			post('bucket_vault_upload_backup', { name: name }).then(function (response) {
				if (!response.success) {
					window.alert((response.data && response.data.message) || 'Upload failed.');
				}
				loadBackups(true);
			});
			return;
		}

		var location = act === 'del-local' ? 'local' : 'remote';
		if (!window.confirm('Delete the ' + location + ' copy of ' + name + '?')) {
			return;
		}
		post('bucket_vault_delete_backup', { location: location, name: name, key: key }).then(function (response) {
			if (!response.success) {
				window.alert((response.data && response.data.message) || 'Delete failed.');
			}
			loadBackups(true);
		});
	}

	var refreshButton = $('bv-refresh-backups');
	var refreshSpinner = $('bv-refresh-spinner');
	if (refreshButton) {
		refreshButton.addEventListener('click', function () {
			if (refreshButton.disabled) {
				return;
			}
			var label = refreshButton.textContent;
			refreshButton.disabled = true;
			refreshButton.textContent = 'Refreshing…';
			if (refreshSpinner) {
				refreshSpinner.hidden = false;
				refreshSpinner.classList.add('is-active');
			}
			if ($('bv-cache-note')) {
				$('bv-cache-note').textContent = 'Fetching the R2 list…';
			}
			loadBackups(true).then(function () {
				refreshButton.disabled = false;
				refreshButton.textContent = label;
				if (refreshSpinner) {
					refreshSpinner.hidden = true;
					refreshSpinner.classList.remove('is-active');
				}
			});
		});
	}

	/* ---------- restore ---------- */

	var restore = { token: '', archive: '', source: '', key: '' };

	function openRestore(name, source, key) {
		restore = { token: '', archive: name, source: source, key: key };
		show($('bv-restore-panel'), true);
		if ($('bv-restore-archive')) {
			$('bv-restore-archive').textContent = name;
		}
		show($('bv-restore-options'), true);
		show($('bv-restore-confirm'), false);
		show($('bv-restore-progress'), false);
		show($('bv-restore-done'), false);
		var panel = $('bv-restore-panel');
		if (panel && panel.scrollIntoView) {
			panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
		}
	}

	var startButton = $('bv-restore-start');
	if (startButton) {
		startButton.addEventListener('click', function () {
			var data = { archive: restore.archive, source: restore.source, remote_key: restore.key };
			if ($('bv-opt-db').checked) {
				data.db = 1;
			}
			if ($('bv-opt-files').checked) {
				data.files = 1;
			}
			if ($('bv-opt-safety').checked) {
				data.safety = 1;
			}
			if ($('bv-opt-prefix').checked) {
				data.update_prefix = 1;
			}
			if ($('bv-opt-drop').checked) {
				data.drop_old = 1;
			}
			if (!data.db && !data.files) {
				window.alert('Select at least the database or the files.');
				return;
			}
			if (!window.confirm('Restore ' + restore.archive + ' over this site?')) {
				return;
			}
			startButton.disabled = true;
			post('bucket_vault_restore_start', data).then(function (response) {
				startButton.disabled = false;
				if (!response.success) {
					window.alert((response.data && response.data.message) || 'Could not start the restore.');
					return;
				}
				restore.token = response.data.token;
				show($('bv-restore-options'), false);
				show($('bv-restore-progress'), true);
				pollRestore({});
			});
		});
	}

	function pollRestore(payload) {
		post('bucket_vault_restore_step', Object.assign({ token: restore.token }, payload)).then(function (response) {
			if (!response.success) {
				showRestoreError((response.data && response.data.message) || 'Restore step failed.');
				return;
			}
			var state = response.data;
			updateRestoreProgress(state);
			if (state.await_confirm) {
				showConfirm(state);
				return;
			}
			if (state.error) {
				showRestoreError(state.error);
				return;
			}
			if (state.done) {
				finishRestore();
				return;
			}
			window.setTimeout(function () {
				pollRestore({});
			}, 700);
		});
	}

	function updateRestoreProgress(state) {
		if ($('bv-restore-step')) {
			$('bv-restore-step').textContent = state.step + (state.archive ? ' · ' + state.archive : '');
		}
		if ($('bv-restore-log')) {
			$('bv-restore-log').textContent = (state.log || []).join('\n');
		}
	}

	function showConfirm(state) {
		var manifest = state.manifest || {};
		var target = state.target || {};
		var rows = [
			['Backup site', manifest.site_url],
			['Current site', target.siteurl],
			['Backup table prefix', manifest.table_prefix],
			['Current table prefix', target.prefix],
			['WordPress version', manifest.wp_version],
			['Created', manifest.created_at],
			['Tables in backup', manifest.db_tables]
		];
		$('bv-diff').innerHTML = rows.map(function (row) {
			return '<tr><th>' + esc(row[0]) + '</th><td>' + esc(row[1]) + '</td></tr>';
		}).join('');
		$('bv-pairs').value = (state.default_pairs || []).map(function (pair) {
			return pair[0] + ' => ' + pair[1];
		}).join('\n');
		show($('bv-restore-confirm'), true);
	}

	var confirmButton = $('bv-confirm-restore');
	if (confirmButton) {
		confirmButton.addEventListener('click', function () {
			show($('bv-restore-confirm'), false);
			show($('bv-restore-progress'), true);
			pollRestore({ bv_action: 'confirm', pairs: $('bv-pairs').value });
		});
	}

	var cancelButton = $('bv-restore-cancel');
	if (cancelButton) {
		cancelButton.addEventListener('click', function () {
			cancelRestore();
		});
	}

	function cancelRestore() {
		if (!restore.token) {
			show($('bv-restore-panel'), false);
			return;
		}
		if (!window.confirm('Cancel the restore? Maintenance mode will be removed.')) {
			return;
		}
		post('bucket_vault_restore_step', { token: restore.token, bv_action: 'cancel' }).then(function () {
			show($('bv-restore-panel'), false);
		});
	}

	function finishRestore() {
		if ($('bv-restore-step')) {
			$('bv-restore-step').textContent = 'Restore finished.';
		}
		show($('bv-restore-done'), true);
		show($('bv-restore-actions'), false);
	}

	function showRestoreError(message) {
		if ($('bv-restore-step')) {
			$('bv-restore-step').textContent = 'Error: ' + message;
		}
		if ($('bv-restore-log')) {
			$('bv-restore-log').textContent += '\nERROR: ' + message;
		}
	}

	var hideButton = $('bv-restore-hide');
	if (hideButton) {
		hideButton.addEventListener('click', function () {
			show($('bv-restore-panel'), false);
		});
	}

	var restoreClose = $('bv-restore-close');
	if (restoreClose) {
		restoreClose.addEventListener('click', function () {
			show($('bv-restore-panel'), false);
		});
	}

	/* ---------- resume ---------- */

	var resumeButton = $('bv-resume-restore');
	if (resumeButton) {
		resumeButton.addEventListener('click', function () {
			post('bucket_vault_restore_state').then(function (response) {
				if (!response.success) {
					window.alert((response.data && response.data.message) || 'No restore in progress.');
					return;
				}
				restore.token = response.data.token;
				show($('bv-restore-panel'), true);
				show($('bv-resume-notice'), false);
				show($('bv-restore-options'), false);
				show($('bv-restore-confirm'), false);
				show($('bv-restore-progress'), true);
				pollRestore({});
			});
		});
	}

	var cancelResumeButton = $('bv-cancel-restore');
	if (cancelResumeButton) {
		cancelResumeButton.addEventListener('click', function () {
			if (!window.confirm('Cancel the restore and remove maintenance mode?')) {
				return;
			}
			post('bucket_vault_restore_state').then(function (response) {
				if (!response.success) {
					return;
				}
				post('bucket_vault_restore_step', { token: response.data.token, bv_action: 'cancel' }).then(function () {
					show($('bv-resume-notice'), false);
				});
			});
		});
	}

	/* ---------- destructive forms ---------- */

	Array.prototype.forEach.call(document.querySelectorAll('form[data-confirm]'), function (form) {
		form.addEventListener('submit', function (event) {
			if (!window.confirm(form.getAttribute('data-confirm'))) {
				event.preventDefault();
			}
		});
	});

	loadBackups(false);
})();
