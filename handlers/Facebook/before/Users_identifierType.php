<?php
/**
 * Validates a facebook xid, which used to be a hard-coded `case 'facebook':`
 * inside Users::hashing(). See patches/users.patch.
 * Sets $result to the normalized value, or leaves it alone to mean "not mine".
 */
function Facebook_before_Users_identifierType($params, &$result)
{
	$type = Q::ifset($params, 'type', null);
	if ($type !== 'facebook') {
		return;
	}
	$identifier = Q::ifset($params, 'identifier', null);
	if (!is_numeric($identifier)) {
		throw new Q_Exception_WrongValue(
			array('field' => 'address', 'range' => 'numeric xid')
		);
	}
	$result = $identifier;
}
