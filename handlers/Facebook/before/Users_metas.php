<?php
/**
 * Appends the fb:app_id meta tag, which used to be hard-coded in
 * Users::metas(). See patches/users.patch.
 */
function Facebook_before_Users_metas($params, &$metas)
{
	$apps = Q_Config::get('Users', 'apps', 'facebook', array());
	if (!$apps) {
		return;
	}
	$app = Q::app();
	$info = isset($apps[$app]) ? $apps[$app] : reset($apps);
	$appId = Q::ifset($info, 'appId', null);
	if (!$appId or !is_array($metas)) {
		return;
	}
	$metas[] = array(
		'name' => 'property', 'value' => 'fb:app_id', 'content' => $appId
	);
}
