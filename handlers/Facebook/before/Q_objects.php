<?php
/**
 * Two jobs, both moved out of the Users plugin — see patches/users.patch.
 *
 * 1. The Facebook SDK polyfills, which Users.php used to include_once at file
 *    scope on EVERY request of every Qbix app. Now they load only when this
 *    plugin is installed, and only when something actually needs them.
 * 2. The Safari third-party-iframe auth payload, which cannot set cookies from
 *    JavaScript and so passes the payload in the request instead.
 *
 * Plus the webhook verification handshake, which arrives as a GET and can
 * therefore never reach Facebook_webhook_post().
 */
function Facebook_before_Q_objects()
{
	$polyfills = FACEBOOK_PLUGIN_DIR . DS . 'classes' . DS . 'Facebook' . DS . 'polyfills.php';
	if (file_exists($polyfills)) {
		include_once($polyfills);
	}

	if ($authPayload = Q_Request::special('Users.authPayload.facebook', null)) {
		$appId = Q::ifset($authPayload, 'appId', Q::app());
		Users_ExternalFrom_Facebook::authenticate($appId);
	}

	if (Q_Request::method() !== 'GET') {
		return;
	}
	$uri = Q_Dispatcher::uri();
	if (!$uri or $uri->module !== 'Facebook' or $uri->action !== 'webhook') {
		return;
	}
	Facebook::respondToWebhookChallenge();
}
