/**
 * @file plugins/generic/scriptvise/js/fileManager.js
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * OJS 3.5: adds a "Scriptvise" column to the workflow's file lists (Vue FileManager), before the "more actions" menu.
 * Each PDF or Word file gets an action ("Check plagiarism", "Checking…", "Report ready") that opens the same check
 * dialog as OJS 3.4, in OJS's side panel. On OJS 3.4 this script does nothing (its file grids get the column on the
 * server). Loaded only for journal managers, editors and site administrators.
 */
(function () {
	var pkp = window.pkp;
	if (!pkp || !pkp.scriptvise || !pkp.registry || typeof pkp.registry.storeExtend !== 'function'
		|| !pkp.modules || !pkp.modules.vue || !pkp.modules.useLegacyGridUrl) {
		return;
	}
	var V = pkp.modules.vue;
	var cfg = pkp.scriptvise;
	// File list → the workflow stage it is shown in (OJS's file access rules need the stage).
	var LISTS = {SUBMISSION_FILES: 1, EDITOR_REVIEW_FILES: 3, FINAL_DRAFT_FILES: 4};
	var FORMATS = /\.(pdf|docx)$/i;
	var MIME = ['application/pdf', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];

	function localized(v) {
		if (!v || typeof v !== 'object') return v || '';
		return v[pkp.currentLocale] || v[Object.keys(v)[0]] || '';
	}

	var Cell = {
		name: 'ScriptviseFileManagerCell',
		props: {file: {type: Object, required: true}, stageId: {type: Number, default: 1}},
		setup: function (props) {
			var label = V.ref(cfg.action);
			var f = props.file;
			var supported = MIME.indexOf(f.mimetype) !== -1 || FORMATS.test(f.path || '') || FORMATS.test(localized(f.name));
			var params = {submissionId: f.submissionId, submissionFileId: f.id, stageId: props.stageId};
			var useUrl = pkp.modules.useLegacyGridUrl.useLegacyGridUrl;
			var labelUrl = useUrl({component: cfg.component, op: 'label', params: params}).url;
			var dialog = useUrl({component: cfg.component, op: 'view', params: params});

			function load() {
				fetch(labelUrl.value, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
					.then(function (r) { return r.json(); })
					.then(function (j) { if (j && j.status) label.value = j.content; })
					.catch(function () {});
			}
			function open() {
				dialog.openLegacyModal({title: cfg.dialogTitle.replace('{file}', localized(f.name))}, load);
			}
			if (supported) V.onMounted(load);

			return function () {
				var TableCell = V.resolveComponent('PkpTableCell');
				var Button = V.resolveComponent('PkpButton');
				return V.h(TableCell, null, {
					default: function () {
						if (!supported || !label.value) return [];
						return [V.h(Button, {isLink: true, onClick: open}, {default: function () { return label.value; }})];
					},
				});
			};
		},
	};

	Object.keys(LISTS).forEach(function (list) {
		pkp.registry.storeExtend('fileManager_' + list, function (piniaContext) {
			piniaContext.store.extender.extendFn('getColumns', function (columns) {
				var out = columns.slice();
				var column = {header: cfg.column, component: Cell, props: {stageId: LISTS[list]}};
				// Before the "more actions" (⋯) column, which is the last one.
				out.splice(Math.max(0, out.length - 1), 0, column);
				return out;
			});
		});
	});
})();
