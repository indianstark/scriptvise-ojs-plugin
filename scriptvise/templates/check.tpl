{**
 * plugins/generic/scriptvise/templates/check.tpl
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * The check dialog for one submission file: Start (one click; or price → confirm, when the journal asks editors to
 * confirm prices) → status → summary and report download.
 *}
<div id="{$svInstance}" class="scriptvise-check" style="line-height: 1.5;" {if $svPolled}data-sv-polled="1"{/if}>
	<style>
		.scriptvise-check .sv-block {ldelim} border: 1px solid #ddd; border-radius: 4px; padding: 1rem; margin-bottom: 1rem; {rdelim}
		.scriptvise-check .sv-block h3 {ldelim} margin: 0 0 .5rem; font-size: 1.05rem; {rdelim}
		.scriptvise-check .sv-price {ldelim} font-size: 1.25rem; font-weight: 700; {rdelim}
		.scriptvise-check .sv-muted {ldelim} color: #555; font-size: .9rem; {rdelim}
		.scriptvise-check .sv-error {ldelim} background: #fdecea; border: 1px solid #f5c2c0; padding: .5rem .75rem; border-radius: 4px; margin: .5rem 0; {rdelim}
		.scriptvise-check .sv-notice {ldelim} background: #fff3cd; border: 1px solid #e0c36a; padding: .5rem .75rem; border-radius: 4px; margin: .5rem 0; {rdelim}
		.scriptvise-check .sv-score {ldelim} font-size: 2rem; font-weight: 700; margin-right: .5rem; {rdelim}
		.scriptvise-check table {ldelim} width: 100%; border-collapse: collapse; margin: .5rem 0; {rdelim}
		.scriptvise-check td {ldelim} border-top: 1px solid #eee; padding: .25rem .25rem; font-size: .9rem; {rdelim}
		.scriptvise-check .sv-actions {ldelim} margin-top: .75rem; display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; {rdelim}
		.scriptvise-check label {ldelim} display: block; margin: .35rem 0; {rdelim}
		.scriptvise-check .sv-part {ldelim} margin: .75rem 0 .25rem; font-size: .95rem; {rdelim}
		.scriptvise-check .sv-ai {ldelim} border-top: 1px solid #eee; margin-top: .75rem; {rdelim}
	</style>

	{if $svSandbox && $svConnected}<p class="sv-notice">{translate key="plugins.generic.scriptvise.sandboxNotice"}</p>{/if}

	{if !$svConnected}
		<p>{translate key="plugins.generic.scriptvise.notConnected"}</p>
		<p><a class="pkp_button" href="{$svSettingsUrl|escape}" target="_top">{translate key="plugins.generic.scriptvise.openSettings"}</a></p>
	{elseif !$svSupported}
		<p>{translate key="plugins.generic.scriptvise.error.unsupportedFile"}</p>
	{else}
		{foreach from=$svServices item=sv}
			{assign var=row value=$sv.row}
			<div class="sv-block" data-sv-service="{$sv.service|escape}" {if $row && ($row->status == 'queued' || $row->status == 'processing')}data-sv-active="1"{/if} {if $sv.autoQuote}data-sv-autoquote="1"{/if}>
				<h3>{$sv.name|escape}</h3>

				{if $svOneClick && (!$row || $row->status == 'quoted' || $row->status == 'failed' || $row->status == 'withdrawn')}
					{* One click: the publisher agreed to Scriptvise's prices when connecting, so no price is shown. *}
					{if $row && $row->status == 'withdrawn' && !$sv.error}<p>{translate key="plugins.generic.scriptvise.withdrawn"}</p>{/if}
					{if $sv.error}<p class="sv-error">{$sv.error|escape}</p>{/if}
					{if $row && $row->status == 'failed'}<p class="sv-muted">{translate key="plugins.generic.scriptvise.notCharged"}</p>{/if}
					<form data-sv-form>
						{if $sv.needsPermission}
							<label><input type="checkbox" name="authorPermission" value="1"> {translate key="plugins.generic.scriptvise.authorPermission"}</label>
						{/if}
						<div class="sv-actions">
							<button type="button" class="pkp_button pkp_button_primary" data-sv-op="start">{translate key="plugins.generic.scriptvise.start" service=$sv.name}</button>
						</div>
						<p class="sv-muted">{translate key="plugins.generic.scriptvise.oneClick.help" organization=$svOrganization|escape}</p>
					</form>

				{elseif $sv.autoQuote}
					<p><span class="pkp_spinner"></span> {translate key="plugins.generic.scriptvise.gettingPrice"}</p>

				{elseif !$row}
					{if $sv.error}<p class="sv-error">{$sv.error|escape}</p>{/if}
					<div class="sv-actions"><button type="button" class="pkp_button" data-sv-op="requote">{translate key="plugins.generic.scriptvise.getPrice"}</button></div>

				{elseif $row->status == 'quoted'}
					{if $sv.error}<p class="sv-notice">{$sv.error|escape}</p>{/if}
					<p class="sv-price">{$row->currency|escape} {$row->amount|escape}</p>
					{if $row->amount == '0.00'}<p class="sv-notice">{translate key="plugins.generic.scriptvise.reuse"}</p>{/if}
					<p class="sv-muted">
						{if $row->word_limit}{translate key="plugins.generic.scriptvise.coversWords" words=$sv.f.wordLimit}{/if}
						{if $row->billing_account}{translate key="plugins.generic.scriptvise.billedTo" organization=$row->billing_account|escape}{/if}
						{translate key="plugins.generic.scriptvise.priceValid" minutes=$sv.quoteMinutes}
					</p>
					<form data-sv-form>
						<input type="hidden" name="rowId" value="{$row->scriptvise_check_row_id|escape}">
						<input type="hidden" name="amount" value="{$row->amount|escape}">
						<label><input type="checkbox" name="confirm" value="1"> {translate key="plugins.generic.scriptvise.confirmPrice" price="`$row->currency` `$row->amount`"}</label>
						{if $sv.needsPermission}
							<label><input type="checkbox" name="authorPermission" value="1"> {translate key="plugins.generic.scriptvise.authorPermission"}</label>
						{/if}
						<p class="sv-muted">{translate key="plugins.generic.scriptvise.whatIsSent"}</p>
						<div class="sv-actions">
							<button type="button" class="pkp_button pkp_button_primary" data-sv-op="start">{translate key="plugins.generic.scriptvise.start" service=$sv.name}</button>
						</div>
					</form>

				{elseif $row->status == 'queued' || $row->status == 'processing'}
					<p><span class="pkp_spinner"></span> {translate key="plugins.generic.scriptvise.running"}</p>
					<p class="sv-muted">{translate key="plugins.generic.scriptvise.runningHelp"}</p>
					{if $sv.error}<p class="sv-error">{$sv.error|escape}</p>{/if}

				{elseif $row->status == 'completed'}
					{assign var=s value=$sv.summary}
					{if $s}
						{if $s.test}<p class="sv-notice">{$s.notice|default:''|escape} {translate key="plugins.generic.scriptvise.testReport"}</p>{/if}
						{if isset($s.overlap_percent)}
							{if isset($s.ai_detection)}<h4 class="sv-part">{translate key="plugins.generic.scriptvise.similarityTitle"}</h4>{/if}
							<p><span class="sv-score">{$s.overlap_percent|escape}%</span>{translate key="plugins.generic.scriptvise.similarText"}
							{if $sv.f.matched && $sv.f.total}<br><span class="sv-muted">{translate key="plugins.generic.scriptvise.matchedWords" matched=$sv.f.matched total=$sv.f.total}</span>{/if}</p>
							{if $s.sources}
								<table>
									{foreach from=$s.sources item=src name=srcs}{if $smarty.foreach.srcs.index < 5}
										<tr><td>{if $src.url}<a href="{$src.url|escape}" target="_blank" rel="noopener noreferrer">{$src.source|escape}</a>{else}{$src.source|escape}{/if}</td><td style="text-align:right; white-space:nowrap;">{$src.percent|escape}%</td></tr>
									{/if}{/foreach}
								</table>
							{/if}
						{/if}
						{if $s.statement}<p class="sv-muted">{$s.statement|escape}</p>{/if}
						{if isset($s.ai_detection)}
							{* Contract v1.7: the AI part, always separate from the similarity score. *}
							<div class="sv-ai" data-sv-ai="{if $sv.f.aiShare !== null}completed{else}missing{/if}">
								<h4 class="sv-part">{translate key="plugins.generic.scriptvise.aiTitle"}</h4>
								{if $sv.f.aiShare !== null}
									<p><span class="sv-score">{$sv.f.aiShare|escape}%</span>{translate key="plugins.generic.scriptvise.aiText"}
									{if $sv.f.humanShare !== null}<br><span class="sv-muted">{translate key="plugins.generic.scriptvise.aiHuman" human=$sv.f.humanShare}</span>{/if}</p>
								{else}
									<p class="sv-notice">{translate key="plugins.generic.scriptvise.aiMissing"}{if $s.ai_detection.reason} {$s.ai_detection.reason|escape}{/if}</p>
								{/if}
								{if $s.ai_detection.statement}<p class="sv-muted">{$s.ai_detection.statement|escape}</p>{/if}
							</div>
						{/if}
					{/if}
					<p class="sv-muted">
						{if $row->charge_amount && !$svOneClick}{translate key="plugins.generic.scriptvise.charged" price="`$row->currency` `$row->charge_amount`"}{/if}
						{if $sv.f.words}{translate key="plugins.generic.scriptvise.wordsChecked" words=$sv.f.words}{/if}
					</p>
					{if $sv.error}<p class="sv-error">{$sv.error|escape}</p>{/if}
					<div class="sv-actions">
						{if $row->report_available}
							<a class="pkp_button pkp_button_primary" href="{$svUrls.download|escape}&amp;rowId={$row->scriptvise_check_row_id|escape}" target="_blank" rel="noopener">{translate key="plugins.generic.scriptvise.download"}</a>
						{else}
							<span class="sv-muted">{translate key="plugins.generic.scriptvise.reportDeleted"}</span>
						{/if}
						<form data-sv-form style="display:inline"><input type="hidden" name="rowId" value="{$row->scriptvise_check_row_id|escape}">
							<button type="button" class="pkp_button pkp_button_offset" data-sv-op="withdraw" data-sv-confirm="{translate|escape key="plugins.generic.scriptvise.withdraw.confirm"}">{translate key="plugins.generic.scriptvise.withdraw"}</button>
						</form>
					</div>

				{elseif $row->status == 'failed'}
					<p class="sv-error">{$sv.error|default:''|escape}</p>
					<p class="sv-muted">{translate key="plugins.generic.scriptvise.notCharged"}</p>
					<div class="sv-actions"><button type="button" class="pkp_button" data-sv-op="requote">{translate key="plugins.generic.scriptvise.tryAgain"}</button></div>

				{else}
					<p>{translate key="plugins.generic.scriptvise.withdrawn"}</p>
					<div class="sv-actions"><button type="button" class="pkp_button" data-sv-op="requote">{translate key="plugins.generic.scriptvise.getPrice"}</button></div>
				{/if}
			</div>
		{/foreach}
		<p class="sv-muted">{translate key="plugins.generic.scriptvise.connectedAs" organization=$svOrganization|escape}</p>
	{/if}

	<script>
	(function () {ldelim}
		var root = document.getElementById({$svInstance|json_encode});
		var urls = {$svUrls|json_encode};
		var csrf = {$svCsrf|json_encode};
		if (!root) return;
		var wasActive = !!root.querySelector('[data-sv-active]');
		// Replaces the dialog's content; when the check's state changed, tells OJS so the file grid's label
		// ("Check plagiarism", "Checking…", "Report ready") is refreshed without reloading the page.
		function replace(json, changed) {ldelim}
			if (!(json && json.status && typeof json.content === 'string')) return;
			var parent = root.parentNode;
			$(root).replaceWith(json.content);
			var now = parent && parent.querySelector('.scriptvise-check');
			if (now && (changed === true || wasActive !== !!now.querySelector('[data-sv-active]'))) {ldelim} $(now).trigger('dataChanged'); {rdelim}
		{rdelim}
		function say(block, text) {ldelim}
			var p = block.querySelector('[data-sv-say]');
			if (!p) {ldelim} p = document.createElement('p'); p.className = 'sv-error'; p.setAttribute('data-sv-say', '1'); block.appendChild(p); {rdelim}
			p.textContent = text;
		{rdelim}
		function fail(block) {ldelim}
			var b = root.querySelector('[data-sv-busy]');
			if (b) {ldelim} b.disabled = false; b.removeAttribute('data-sv-busy'); {rdelim}
			say(block, {translate|json_encode key="plugins.generic.scriptvise.error.network"});
		{rdelim}
		root.addEventListener('click', function (e) {ldelim}
			var btn = e.target.closest('[data-sv-op]');
			if (!btn || btn.disabled) return;
			var block = btn.closest('[data-sv-service]');
			var op = btn.getAttribute('data-sv-op');
			if (btn.getAttribute('data-sv-confirm') && !window.confirm(btn.getAttribute('data-sv-confirm'))) return;
			var data = {ldelim} csrfToken: csrf, service: block.getAttribute('data-sv-service') {rdelim};
			var form = btn.closest('[data-sv-form]') || block.querySelector('[data-sv-form]');
			if (form) {ldelim}
				$(form).serializeArray().forEach(function (f) {ldelim} data[f.name] = f.value; {rdelim});
			{rdelim}
			if (op === 'start' && form && form.querySelector('[name="confirm"]') && data.confirm !== '1') {ldelim} say(block, {translate|json_encode key="plugins.generic.scriptvise.error.confirmPrice"}); return; {rdelim}
			btn.disabled = true; btn.setAttribute('data-sv-busy', '1');
			$.post(urls[op], data, function (json) {ldelim} replace(json, op !== 'requote'); {rdelim}, 'json').fail(function () {ldelim} fail(block); {rdelim});
		{rdelim});
		var quoting = root.querySelector('[data-sv-autoquote]');
		var active = root.querySelector('[data-sv-active]');
		if (quoting) {ldelim}
			// No price yet: ask Scriptvise for one now (free; nothing is sent but the file's size, hash and word estimate).
			$.post(urls.requote, {ldelim} csrfToken: csrf, service: quoting.getAttribute('data-sv-service') {rdelim}, function (json) {ldelim} replace(json, false); {rdelim}, 'json')
				.fail(function () {ldelim} fail(quoting); {rdelim});
		{rdelim} else if (active) {ldelim}
			// The first status read comes quickly after opening; then every 8 seconds while the dialog is open.
			setTimeout(function () {ldelim}
				if (!document.body.contains(root)) return;
				$.get(urls.refresh, {ldelim} service: active.getAttribute('data-sv-service') {rdelim}, function (json) {ldelim} replace(json, false); {rdelim}, 'json');
			{rdelim}, root.hasAttribute('data-sv-polled') ? 8000 : 500);
		{rdelim}
	{rdelim})();
	</script>
</div>
