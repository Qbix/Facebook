<?php
/**
 * Facebook Page webhook: leadgen, mentions, feed, and Messenger.
 *
 * Meta's GET verification handshake is answered in Facebook/before/Q_objects,
 * because Qbix fires Q/post only for POST requests.
 *
 * Everything dispatched here is a PURE event — a notification for the app to
 * hook, not a call into a handler this plugin ships. Without the pure flag,
 * Q::event looks for a main handler file and the dispatch dies on the first
 * field nobody has written a handler for.
 */
function Facebook_webhook_post()
{
	$body = file_get_contents('php://input');
	if (!Facebook::verifyWebhookSignature($body)) {
		Q::log("Facebook/webhook: rejected unsigned payload from " . Q_Request::ip(), 'Facebook');
		http_response_code(403);
		exit;
	}

	$data = Q::json_decode($body, true);
	if (!$data or Q::ifset($data, 'object', '') !== 'page') {
		http_response_code(200);
		exit;
	}

	foreach (Q::ifset($data, 'entry', array()) as $entry) {
		foreach (Q::ifset($entry, 'messaging', array()) as $event) {
			$senderId = Q::ifset($event, 'sender', 'id', null);
			if (!$senderId) {
				continue;
			}
			$common = array(
				'platform' => 'facebook',
				'senderId' => $senderId,
				'pageId' => Q::ifset($event, 'recipient', 'id', null),
				'timestamp' => Q::ifset($event, 'timestamp', time())
			);

			// Ad attribution rides in on the FIRST message only.
			$referral = Q::ifset($event, 'referral', null);
			if (!$referral) { $referral = Q::ifset($event, 'message', 'referral', null); }
			if (!$referral) { $referral = Q::ifset($event, 'postback', 'referral', null); }
			if ($referral) {
				$ref = Q::ifset($referral, 'ref', null);
				// An m.me deep link or a Click-to-Message ad both land here.
				// If the ref is one of ours it points at an intent or an invite,
				// which is the whole auth onramp — same shape as Telegram's
				// start parameter.
				$resolved = Facebook::handleRef($ref);
				if ($resolved and $resolved['type'] === 'intent') {
					try {
						$resolved['object']->accept();
						$resolved['object']->complete(array(
							'platform' => 'facebook',
							'xid' => $senderId
						));
					} catch (Exception $e) {
						Q::log("Facebook: intent accept failed — " . $e->getMessage(), 'Facebook');
					}
				}
				Q::event('Facebook/webhook/referral', array_merge($common, array(
					'referral' => $referral,
					'adId' => Q::ifset($referral, 'ad_id', null),
					'ref' => $ref,
					'resolved' => $resolved,
					'source' => Q::ifset($referral, 'source', null)
				)), true);
			}
			$message = Q::ifset($event, 'message', null);
			if ($message) {
				Q::event('Facebook/webhook/message', array_merge($common, array(
					'message' => $message,
					'text' => Q::ifset($message, 'text', null),
					'quickReplyPayload' => Q::ifset($message, 'quick_reply', 'payload', null),
					'isEcho' => !empty($message['is_echo'])
				)), true);
			}
			$postback = Q::ifset($event, 'postback', null);
			if ($postback) {
				Q::event('Facebook/webhook/postback', array_merge($common, array(
					'postback' => $postback,
					'payload' => Q::ifset($postback, 'payload', null)
				)), true);
			}
			if (!empty($event['pass_thread_control'])) {
				Q::event('Facebook/webhook/threadControl', array_merge($common, array(
					'passThreadControl' => $event['pass_thread_control']
				)), true);
			}
		}

		foreach (Q::ifset($entry, 'changes', array()) as $change) {
			$field = Q::ifset($change, 'field', null);
			$value = Q::ifset($change, 'value', array());
			if ($field === 'leadgen') {
				// IDs only — the answers need Facebook::getLead(), within 90 days
				Q::event('Facebook/webhook/leadgen', array(
					'leadgenId' => Q::ifset($value, 'leadgen_id', null),
					'pageId' => Q::ifset($value, 'page_id', null),
					'formId' => Q::ifset($value, 'form_id', null),
					'adId' => Q::ifset($value, 'ad_id', null),
					'createdTime' => Q::ifset($value, 'created_time', null),
					'value' => $value
				), true);
				continue;
			}
			if (in_array($field, Q_Config::get('Facebook', 'webhookFields', array()))) {
				Q::event("Facebook/webhook/$field", compact('value', 'entry'), true);
			}
		}
	}

	http_response_code(200);
	exit;
}
