{**
 * plugins/generic/scriptvise/templates/settingsForm.tpl
 *
 * Copyright (c) 2026 SASACO L.L.C-FZ
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * Scriptvise plugin settings: client credentials, connection to the journal's Scriptvise organisation, services.
 *}
<script>
	$(function() {ldelim}
		$('#scriptviseSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
		$('#scriptviseDisconnect').on('click', function(e) {ldelim}
			e.preventDefault();
			if (!confirm({translate|json_encode key="plugins.generic.scriptvise.settings.disconnect.confirm"})) return;
			$.post({$svDisconnectUrl|json_encode}, {ldelim}csrfToken: {$svCsrf|json_encode}{rdelim}).always(function() {ldelim} window.location.reload(); {rdelim});
		{rdelim});
	{rdelim});
</script>

<form class="pkp_form" id="scriptviseSettingsForm" method="post" action="{url router=\PKP\core\PKPApplication::ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="scriptviseSettingsFormNotification"}

	<p>{translate key="plugins.generic.scriptvise.settings.intro"}</p>

	{fbvFormArea id="scriptviseConnection" title="plugins.generic.scriptvise.settings.connection"}
		<div class="scriptvise-connection" style="padding: 0.75rem 1rem; border: 1px solid #ddd; border-radius: 4px; margin-bottom: 1rem;">
			{if $svConnected}
				<p><strong>{translate key="plugins.generic.scriptvise.settings.connectedTo" organization=$svOrganization|escape}</strong>
				{if $svConnectedEnvironment == 'sandbox'}<span style="margin-left: .5rem; padding: 0 .4rem; background: #fff3cd; border: 1px solid #e0c36a; border-radius: 3px;">{translate key="plugins.generic.scriptvise.sandbox"}</span>{/if}</p>
				<p class="pkp_help">{translate key="plugins.generic.scriptvise.settings.billingAgreed" organization=$svOrganization|escape}</p>
				<p><a class="pkp_button" href="{$svConnectUrl|escape}" target="_top">{translate key="plugins.generic.scriptvise.settings.reconnect"}</a>
				<button type="button" class="pkp_button pkp_button_offset" id="scriptviseDisconnect">{translate key="plugins.generic.scriptvise.settings.disconnect"}</button></p>
			{elseif $svHasSecret}
				<p>{translate key="plugins.generic.scriptvise.settings.notConnected"}</p>
				<p class="pkp_help">{translate key="plugins.generic.scriptvise.settings.billingAgreement"}</p>
				<p><a class="pkp_button pkp_button_primary" href="{$svConnectUrl|escape}" target="_top">{translate key="plugins.generic.scriptvise.settings.connect"}</a></p>
			{else}
				<p>{translate key="plugins.generic.scriptvise.settings.enterCredentialsFirst"}</p>
			{/if}
		</div>
	{/fbvFormArea}

	{fbvFormArea id="scriptviseCredentials" title="plugins.generic.scriptvise.settings.credentials"}
		{fbvFormSection list=true title="plugins.generic.scriptvise.settings.environment"}
			{fbvElement type="radio" id="environmentSandbox" name="environment" value="sandbox" checked=$environment!='production' label="plugins.generic.scriptvise.settings.environment.sandbox"}
			{fbvElement type="radio" id="environmentProduction" name="environment" value="production" checked=$environment=='production' label="plugins.generic.scriptvise.settings.environment.production"}
		{/fbvFormSection}
		{fbvFormSection}
			{fbvElement type="text" id="clientId" value=$clientId label="plugins.generic.scriptvise.settings.clientId" maxlength="60"}
		{/fbvFormSection}
		{fbvFormSection}
			{fbvElement type="text" password=true id="clientSecret" value="" label="plugins.generic.scriptvise.settings.clientSecret"}
			{if $svHasSecret}<p class="pkp_help">{translate key="plugins.generic.scriptvise.settings.secretKept"}</p>{/if}
		{/fbvFormSection}
		{fbvFormSection}
			{fbvElement type="text" password=true id="webhookSecret" value="" label="plugins.generic.scriptvise.settings.webhookSecret"}
			<p class="pkp_help">{if $svHasWebhookSecret}{translate key="plugins.generic.scriptvise.settings.secretKept"} {/if}{translate key="plugins.generic.scriptvise.settings.webhookSecret.help"}</p>
		{/fbvFormSection}
		<div class="pkp_help" style="margin: 0 0 1rem;">
			<p>{translate key="plugins.generic.scriptvise.settings.register"}</p>
			<p>{translate key="plugins.generic.scriptvise.settings.siteAddress"}<br><code style="user-select: all;">{$svSiteAddress|escape}</code></p>
			<p>{translate key="plugins.generic.scriptvise.settings.derived"}<br>
				{translate key="plugins.generic.scriptvise.settings.redirectUri"} <code style="user-select: all;">{$svRedirectUri|escape}</code><br>
				{translate key="plugins.generic.scriptvise.settings.webhookUrl"} <code style="user-select: all;">{$svWebhookUrl|escape}</code></p>
		</div>
	{/fbvFormArea}

	{fbvFormArea id="scriptviseEditors" title="plugins.generic.scriptvise.settings.editors"}
		{fbvFormSection list=true}
			<input type="hidden" name="confirmPriceShown" value="1">
			<li><label><input type="checkbox" name="confirmPrice" value="1" {if $svConfirmPrice}checked{/if}> {translate key="plugins.generic.scriptvise.settings.confirmPrice"}</label></li>
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormArea id="scriptviseAuthors" title="plugins.generic.scriptvise.settings.authors"}
		{fbvFormSection list=true}
			<input type="hidden" name="authorLinkShown" value="1">
			<li><label><input type="checkbox" name="authorLink" value="1" {if $svAuthorLink}checked{/if}> {translate key="plugins.generic.scriptvise.settings.authorLink"}</label></li>
		{/fbvFormSection}
	{/fbvFormArea}

	{fbvFormButtons}
</form>
