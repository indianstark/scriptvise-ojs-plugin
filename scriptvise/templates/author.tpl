{**
 * plugins/generic/scriptvise/templates/author.tpl
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * The author's popup: check the manuscript on Scriptvise, registering (or signing in) and paying there.
 *}
<div class="scriptvise-author" style="line-height: 1.5;">
	{if $svSandbox}<p style="background: #fff3cd; border: 1px solid #e0c36a; padding: .5rem .75rem; border-radius: 4px;">{translate key="plugins.generic.scriptvise.author.sandbox"}</p>{/if}
	<h3 style="margin: 0 0 .5rem; font-size: 1.1rem;">{translate key="plugins.generic.scriptvise.author.title"}</h3>
	<p>{translate key="plugins.generic.scriptvise.author.intro"}</p>
	<ol style="margin: .5rem 0 1rem 1.25rem; padding: 0; list-style: decimal;">
		<li>{translate key="plugins.generic.scriptvise.author.step1"}</li>
		<li>{translate key="plugins.generic.scriptvise.author.step2" file=$svFileName|escape}</li>
		<li>{translate key="plugins.generic.scriptvise.author.step3"}</li>
	</ol>
	<p style="display: flex; gap: .5rem; flex-wrap: wrap; align-items: center;">
		<a class="pkp_button pkp_button_primary" href="{$svAuthorUrl|escape}" target="_blank" rel="noopener">{translate key="plugins.generic.scriptvise.author.open"}</a>
		<a class="pkp_button" href="{$svRegisterUrl|escape}" target="_blank" rel="noopener">{translate key="plugins.generic.scriptvise.author.register"}</a>
	</p>
	<p style="color: #555; font-size: .9rem;">{translate key="plugins.generic.scriptvise.author.privacy" journal=$svJournal|escape}</p>
</div>
