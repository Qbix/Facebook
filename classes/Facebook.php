<?php
/**
 * Facebook Pages: tagged posts, comments, lead ads and Messenger.
 *
 * This plugin is the base layer. Instagram's Graph API surfaces run over
 * graph.facebook.com, authenticate through Facebook Login for Business and
 * need a linked Facebook Page, so the Instagram plugin depends on this one
 * and not the other way round. Nothing here may reference Instagram.
 *
 * Facebook and Instagram remain different products with different permissions
 * sharing one app and one consent. Neither grants the other: Instagram tags
 * need instagram_manage_comments, Page tags need pages_read_user_content.
 *
 * @class Facebook
 */
class Facebook
{
	/**
	 * Posts that tagged a Page — GET /{page-id}/tagged.
	 *
	 * Two things to expect here, both by design on Meta's side: posts from
	 * other Pages only appear if those Pages are authentic, and posts from
	 * individual people depend on their own privacy settings. This edge is
	 * lossier than the Instagram /tags edge; a partial result is normal.
	 *
	 * @method getPageTagged
	 * @static
	 * @param {string} $appId
	 * @param {array} [$options] pageId, limit, after, fields, userId
	 * @return {array|null} {data: [...], paging: {...}}
	 */
	static function getPageTagged($appId, $options = array())
	{
		$ef = self::userExternalFrom($appId, Q::ifset($options, 'userId', null));
		if (!$ef) {
			return null;
		}
		$pageId = Q::ifset($options, 'pageId', $ef->getExtra('pageId', null));
		$pageToken = $ef->getExtra('pageAccessToken', null);
		if (!$pageId) {
			return null;
		}
		$fields = Q::ifset($options, 'fields',
			'id,message,story,created_time,permalink_url,full_picture,from{id,name}');
		$limit = (int)Q::ifset($options, 'limit', 25);
		$url = "/$pageId/tagged?fields=$fields&limit=$limit";
		if (!empty($options['after'])) {
			$url .= '&after=' . urlencode($options['after']);
		}
		// The /tagged edge wants the PAGE token, not the user token
		return $ef->graphRequestWithToken('GET', $url, $pageToken);
	}

	/**
	 * Import posts that tagged the Page into a category stream, so Facebook
	 * tags land on the same wall as Instagram ones.
	 *
	 * Unlike the Instagram path this never calls oEmbed or scrapes a page:
	 * /tagged returns full_picture directly, so the image URL is already in
	 * hand and only needs downloading.
	 *
	 * @method syncPageTagged
	 * @static
	 * @param {string} $appId
	 * @param {string} $categoryPublisherId
	 * @param {string} $categoryStreamName
	 * @param {array} [$options] pageId, limit, relationType, userId
	 * @return {integer} number of posts imported or already present
	 */
	static function syncPageTagged($appId, $categoryPublisherId, $categoryStreamName, $options = array())
	{
		$response = self::getPageTagged($appId, $options);
		$items = Q::ifset($response, 'data', array());
		$relationType = Q::ifset($options, 'relationType',
			Q_Config::get('Facebook', 'relationType', 'Streams/images'));
		$count = 0;
		$seen = array();
		foreach ($items as $item) {
			$postId = Q::ifset($item, 'id', null);
			$picture = Q::ifset($item, 'full_picture', null);
			if (!$postId or !$picture or isset($seen[$postId])) {
				continue;
			}
			$seen[$postId] = true;
			try {
				$stream = self::importPost(
					$item, $categoryPublisherId, $categoryStreamName, $relationType
				);
			} catch (Exception $e) {
				Q::log("Facebook: import failed for $postId — " . $e->getMessage(), 'Facebook');
				continue;
			}
			if ($stream) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Turn one Graph API post object into a Streams/image related to a category.
	 * Named by post ID, so re-running the sync is idempotent — the same
	 * property the Instagram side gets from the shortcode.
	 * @method importPost
	 * @static
	 * @protected
	 */
	protected static function importPost($item, $categoryPublisherId, $categoryStreamName, $relationType)
	{
		$postId = $item['id'];
		$streamName = 'Streams/image/facebook/' . preg_replace('#[^A-Za-z0-9_]#', '_', $postId);
		$existing = Streams::fetchOne(null, $categoryPublisherId, $streamName);
		if ($existing) {
			self::relate($existing, $categoryPublisherId, $categoryStreamName, $relationType);
			return $existing;
		}

		$message = Q::ifset($item, 'message', Q::ifset($item, 'story', ''));
		$author = Q::ifset($item, 'from', 'name', '');
		$title = $message ? mb_substr($message, 0, 100) : ($author ? "Post by $author" : 'Facebook post');

		$stream = Streams::fetchOneOrCreate(
			$categoryPublisherId, $categoryPublisherId, $streamName,
			array('fields' => array(
				'type' => 'Streams/image',
				'name' => $streamName,
				'title' => $title,
				'attributes' => array(
					'platformUrl'      => Q::ifset($item, 'permalink_url', null),
					'platformUser'     => $author,
					'platformCaption'  => $message,
					'platformSource'   => 'fb-tag',
					'platformThumbnailUrl' => $item['full_picture'],
					'facebookPostId'    => $postId,
					'facebookAuthorId'  => Q::ifset($item, 'from', 'id', null)
				)
			), 'skipAccess' => true),
			$results
		);
		if (!$stream) {
			return null;
		}
		if (!empty($results['created'])) {
			try {
				self::importImageFor($stream, $item['full_picture']);
			} catch (Exception $e) {
				Q::log("Facebook: icon import failed for $postId — " . $e->getMessage(), 'Facebook');
			}
		}
		self::relate($stream, $categoryPublisherId, $categoryStreamName, $relationType);
		return $stream;
	}

	/**
	 * @method relate
	 * @static
	 * @protected
	 */
	protected static function relate($stream, $catPub, $catName, $relationType)
	{
		try {
			Streams::relate(
				$catPub, $catPub, $catName, $relationType,
				$stream->publisherId, $stream->name,
				array('weight' => time(), 'skipAccess' => true)
			);
		} catch (Exception $e) {
			// already related
		}
	}

	// =========================================================================
	// Comments on Page posts
	// Needs pages_read_engagement + pages_manage_engagement, and the PAGE token
	// =========================================================================

	/**
	 * Comments on a Page post.
	 * @method getComments
	 * @static
	 * @param {string} $appId
	 * @param {string} $postId
	 * @param {array} [$options] limit, after, order (chronological|reverse_chronological), filter
	 * @return {array|null}
	 */
	static function getComments($appId, $postId, $options = array())
	{
		$fields = Q::ifset($options, 'fields',
			'id,message,created_time,like_count,is_hidden,from{id,name},comments{id,message,from{id,name}}');
		$limit = (int)Q::ifset($options, 'limit', 50);
		$order = Q::ifset($options, 'order', 'chronological');
		$url = "/$postId/comments?fields=$fields&limit=$limit&order=$order";
		if (!empty($options['filter'])) {
			$url .= '&filter=' . urlencode($options['filter']);
		}
		if (!empty($options['after'])) {
			$url .= '&after=' . urlencode($options['after']);
		}
		return self::pageRequest($appId, 'GET', $url, null, $options);
	}

	/**
	 * Reply to a comment, as the Page. Posting to a comment's own /comments
	 * edge is how a threaded reply is made; the same call against a post ID
	 * leaves a top-level comment instead.
	 * @method replyToComment
	 * @static
	 * @param {string} $appId
	 * @param {string} $commentId
	 * @param {string} $message
	 * @param {array} [$options] attachmentUrl, userId
	 * @return {array|null}
	 */
	static function replyToComment($appId, $commentId, $message, $options = array())
	{
		$params = array('message' => $message);
		if (!empty($options['attachmentUrl'])) {
			$params['attachment_url'] = $options['attachmentUrl'];
		}
		return self::pageRequest($appId, 'POST', "/$commentId/comments", $params, $options);
	}

	/**
	 * Leave a top-level comment on a Page post.
	 * @method commentOnPost
	 * @static
	 */
	static function commentOnPost($appId, $postId, $message, $options = array())
	{
		return self::pageRequest($appId, 'POST', "/$postId/comments",
			array('message' => $message), $options);
	}

	/**
	 * Hide or unhide a comment. Hidden comments stay visible to their author
	 * and their friends, and it is reversible — prefer this to deleting.
	 * @method hideComment
	 * @static
	 */
	static function hideComment($appId, $commentId, $hide = true, $options = array())
	{
		return self::pageRequest($appId, 'POST', "/$commentId",
			array('is_hidden' => $hide ? 'true' : 'false'), $options);
	}

	/**
	 * Delete a comment. Irreversible.
	 * @method deleteComment
	 * @static
	 */
	static function deleteComment($appId, $commentId, $options = array())
	{
		return self::pageRequest($appId, 'DELETE', "/$commentId", null, $options);
	}

	/**
	 * Reply to a public comment with a private Messenger message.
	 * One per comment, within 7 days. Needs pages_messaging.
	 * @method privateReplyToComment
	 * @static
	 */
	static function privateReplyToComment($appId, $commentId, $text, $options = array())
	{
		return self::pageRequest($appId, 'POST', '/me/messages', array(
			'recipient' => Q::json_encode(array('comment_id' => $commentId)),
			'message' => Q::json_encode(array('text' => $text))
		), $options);
	}

	// =========================================================================
	// Lead ads
	// Needs ads_management + leads_retrieval + pages_manage_ads
	//       + pages_show_list + pages_read_engagement, ALL via App Review
	// =========================================================================

	/**
	 * The answers somebody gave to an instant form, by leadgen_id.
	 *
	 * The leadgen webhook carries only IDs — this is the call that returns what
	 * the person actually typed. Answers live in field_data as a list of
	 * {name, values}, so flattenLead() is usually what you want instead.
	 *
	 * Leads are only retrievable for 90 days. The rate limit is derived from
	 * how many leads the Page created in that window, so a Page with few leads
	 * has a correspondingly small allowance.
	 * @method getLead
	 * @static
	 * @param {string} $appId
	 * @param {string} $leadgenId
	 * @param {array} [$options] fields, userId
	 * @return {array|null}
	 */
	static function getLead($appId, $leadgenId, $options = array())
	{
		$fields = Q::ifset($options, 'fields',
			'id,created_time,ad_id,ad_name,adset_id,campaign_id,form_id,'
			. 'platform,is_organic,field_data,custom_disclaimer_responses');
		return self::pageRequest($appId, 'GET', "/$leadgenId?fields=$fields", null, $options);
	}

	/**
	 * Bulk-read every lead for a form. Use this to backfill; use the webhook
	 * for anything time-sensitive.
	 * @method getFormLeads
	 * @static
	 * @param {string} $appId
	 * @param {string} $formId
	 * @param {array} [$options] limit, after, since, until, userId
	 * @return {array|null}
	 */
	static function getFormLeads($appId, $formId, $options = array())
	{
		$limit = (int)Q::ifset($options, 'limit', 50);
		$url = "/$formId/leads?limit=$limit";
		foreach (array('after', 'since', 'until') as $k) {
			if (!empty($options[$k])) {
				$url .= "&$k=" . urlencode($options[$k]);
			}
		}
		return self::pageRequest($appId, 'GET', $url, null, $options);
	}

	/**
	 * The instant forms defined on the Page.
	 * @method getLeadForms
	 * @static
	 */
	static function getLeadForms($appId, $options = array())
	{
		$pageId = self::pageId($appId, $options);
		if (!$pageId) {
			return null;
		}
		return self::pageRequest($appId, 'GET',
			"/$pageId/leadgen_forms?fields=id,name,status,questions,leads_count",
			null, $options);
	}

	/**
	 * Turn a lead's field_data into a plain name => value map.
	 * field_data is a list of {name, values:[...]}, which is awkward to read
	 * and easy to index wrongly; multi-value answers keep their array.
	 * @method flattenLead
	 * @static
	 * @param {array} $lead As returned by getLead()
	 * @return {array}
	 */
	static function flattenLead($lead)
	{
		$out = array();
		foreach (Q::ifset($lead, 'field_data', array()) as $field) {
			$name = Q::ifset($field, 'name', null);
			if ($name === null) {
				continue;
			}
			$values = Q::ifset($field, 'values', array());
			$out[$name] = count($values) === 1 ? $values[0] : $values;
		}
		return $out;
	}

	// =========================================================================
	// Messenger
	// Needs pages_messaging. Conversations are user-initiated: 24-hour standard
	// window, extendable to 7 days with the HUMAN_AGENT tag.
	// =========================================================================

	/**
	 * Send a Messenger message to someone who has messaged the Page.
	 * @method sendMessage
	 * @static
	 * @param {string} $appId
	 * @param {string} $recipientId Page-scoped ID (PSID) from the webhook
	 * @param {string} $text
	 * @param {array} [$options] messageTag, messagingType, quickReplies, userId
	 * @return {array|null}
	 */
	static function sendMessage($appId, $recipientId, $text, $options = array())
	{
		$message = array('text' => $text);
		if (!empty($options['quickReplies'])) {
			$message['quick_replies'] = $options['quickReplies'];
		}
		$params = array(
			'recipient' => Q::json_encode(array('id' => $recipientId)),
			'message' => Q::json_encode($message),
			'messaging_type' => Q::ifset($options, 'messagingType', 'RESPONSE')
		);
		if (!empty($options['messageTag'])) {
			$params['messaging_type'] = 'MESSAGE_TAG';
			$params['tag'] = $options['messageTag'];
		}
		return self::pageRequest($appId, 'POST', '/me/messages', $params, $options);
	}

	/**
	 * Ask a question with tappable answers. The reply arrives on the messages
	 * webhook with message.quick_reply.payload set to the payload you chose
	 * here — which is how the app runs its own Q&A without an instant form,
	 * and gets structured answers back rather than free text to parse.
	 * @method askQuestion
	 * @static
	 * @param {string} $appId
	 * @param {string} $recipientId
	 * @param {string} $text
	 * @param {array} $answers Either array('Yes' => 'PAYLOAD_YES', ...) or a
	 *  plain list, in which case the payload is the label
	 * @param {array} [$options]
	 * @return {array|null}
	 */
	static function askQuestion($appId, $recipientId, $text, $answers, $options = array())
	{
		$quick = array();
		foreach ($answers as $label => $payload) {
			if (is_int($label)) {
				$label = $payload;
			}
			$quick[] = array(
				'content_type' => 'text',
				'title' => mb_substr($label, 0, 20), // Meta truncates past 20
				'payload' => (string)$payload
			);
		}
		return self::sendMessage($appId, $recipientId, $text,
			array_merge($options, array('quickReplies' => $quick)));
	}

	/**
	 * The message history of a conversation. Useful after a Messenger Lead Ad
	 * flow hands the thread back, since webhooks are not delivered to your app
	 * while Meta's own lead flow is running — so this is how you read what the
	 * person answered during it.
	 * @method getConversation
	 * @static
	 * @param {string} $appId
	 * @param {string} $psid
	 * @param {array} [$options]
	 * @return {array|null}
	 */
	static function getConversation($appId, $psid, $options = array())
	{
		$pageId = self::pageId($appId, $options);
		if (!$pageId) {
			return null;
		}
		$url = "/$pageId/conversations?user_id=" . urlencode($psid)
			. '&fields=messages{id,message,from,to,created_time}';
		return self::pageRequest($appId, 'GET', $url, null, $options);
	}

	// =========================================================================
	// Plumbing
	// =========================================================================

	/**
	 * @method pageId
	 * @static
	 * @protected
	 */
	protected static function pageId($appId, $options = array())
	{
		if (!empty($options['pageId'])) {
			return $options['pageId'];
		}
		$ef = self::userExternalFrom($appId, Q::ifset($options, 'userId', null));
		return $ef ? $ef->getExtra('pageId', null) : null;
	}

	/**
	 * Every Page-side call goes through here, so the Page token is used rather
	 * than the user token. They hang off the same ExternalFrom record and using
	 * the wrong one fails in confusing ways.
	 * @method pageRequest
	 * @static
	 * @protected
	 */
	protected static function pageRequest($appId, $method, $url, $params = null, $options = array())
	{
		$ef = self::userExternalFrom($appId, Q::ifset($options, 'userId', null));
		if (!$ef) {
			return null;
		}
		$token = Q::ifset($options, 'pageAccessToken',
			$ef->getExtra('pageAccessToken', null));
		return $ef->graphRequestWithToken($method, $url, $token, $params);
	}

	/**
	 * Subscribe the app to Page webhook fields. Note that Instagram webhooks
	 * canNOT be subscribed this way — Meta requires those to be configured in
	 * the App Dashboard, so the two halves have different setup paths.
	 * @method subscribePageWebhooks
	 * @static
	 * @param {string} $appId
	 * @param {array} [$fields] defaults to mention, feed
	 * @return {array|null}
	 */
	static function subscribePageWebhooks($appId, $fields = null, $userId = null)
	{
		$ef = self::userExternalFrom($appId, $userId);
		if (!$ef) {
			return null;
		}
		$pageId = $ef->getExtra('pageId', null);
		$pageToken = $ef->getExtra('pageAccessToken', null);
		if (!$pageId or !$pageToken) {
			return null;
		}
		// leadgen needs leads_retrieval on the token or the subscribe call fails
		// with an explicit permission error; messaging_referrals is what carries
		// ad_id on a Click-to-Message arrival.
		$fields = $fields ? $fields : Q_Config::get('Facebook', 'webhookFields',
			array('mention', 'feed', 'leadgen', 'messages',
				'messaging_postbacks', 'messaging_referrals', 'messaging_handovers'));
		return $ef->graphRequestWithToken('POST', "/$pageId/subscribed_apps", $pageToken, array(
			'subscribed_fields' => implode(',', $fields)
		));
	}

	// =========================================================================
	// Identity and plumbing that used to live in the Instagram plugin
	// =========================================================================

	/**
	 * The Users_ExternalFrom_Facebook record carrying this app's tokens.
	 * @method userExternalFrom
	 * @static
	 * @param {string} $appId
	 * @param {string} [$userId] Defaults to the logged-in user
	 * @return {Users_ExternalFrom_Facebook|null}
	 */
	static function userExternalFrom($appId, $userId = null)
	{
		if (!$userId) {
			$user = Users::loggedInUser(false);
			if (!$user) {
				return null;
			}
			$userId = $user->id;
		}
		list($appId, $appInfo) = Users::appInfo('facebook', $appId, true);
		$xid = Users_ExternalTo::fetchXid('facebook', $appId, $userId);
		if (!$xid) {
			return null;
		}
		return Users_ExternalFrom::select()->where(array(
			'platform' => 'facebook', 'appId' => $appId, 'xid' => $xid
		))->fetchDbRow();
	}

	/**
	 * Download a remote image into a stream's icon directory.
	 * Path is fixed by Streams::importIcon at
	 *   APP_WEB_DIR/Q/uploads/Streams/{splitPublisherId}/{streamName}/icon/{time}/
	 * so Streams/image/facebook/ is a natural symlink point.
	 * The 4th argument is a Q/images SIZES key, not a stream type; and
	 * Q_Image::save already calls Q_Utils::canWriteToPath, so do not.
	 * @method importImageFor
	 * @static
	 */
	static function importImageFor($stream, $imageUrl)
	{
		$save = Q_Config::get('Facebook', 'storage', 'sizes', 'Streams/image');
		return Streams::importIcon(
			$stream->publisherId, $stream->name, $imageUrl, $save,
			array('skipAccess' => true)
		);
	}

	/**
	 * Verify Meta's X-Hub-Signature-256 against the RAW request body.
	 * Fails closed when no app secret is configured — an unconfigured install
	 * must not be an open endpoint.
	 * @method verifyWebhookSignature
	 * @static
	 */
	static function verifyWebhookSignature($body, $appId = null)
	{
		list($appId, $appInfo) = Users::appInfo('facebook', $appId, true);
		$appSecret = Q::ifset($appInfo, 'appSecret', Q::ifset($appInfo, 'secret', null));
		if (!$appSecret) {
			return false;
		}
		$header = null;
		foreach (array('HTTP_X_HUB_SIGNATURE_256', 'HTTP_X_HUB_SIGNATURE') as $k) {
			if (!empty($_SERVER[$k])) { $header = $_SERVER[$k]; break; }
		}
		if (!$header or strpos($header, '=') === false) {
			return false;
		}
		list($algo, $signature) = explode('=', $header, 2);
		$algo = ($algo === 'sha1') ? 'sha1' : 'sha256';
		return hash_equals(hash_hmac($algo, $body, $appSecret), $signature);
	}

	/**
	 * Answer Meta's GET verification handshake by echoing hub.challenge.
	 * Qbix fires Q/post only for POST, so this cannot live in the post handler.
	 * @method respondToWebhookChallenge
	 * @static
	 */
	static function respondToWebhookChallenge($appId = null)
	{
		$mode = Q::ifset($_GET, 'hub_mode', null);
		$token = Q::ifset($_GET, 'hub_verify_token', null);
		$challenge = Q::ifset($_GET, 'hub_challenge', null);
		if ($mode === null and $challenge === null) {
			return false;
		}
		list($appId, $appInfo) = Users::appInfo('facebook', $appId, true);
		$expected = Q::ifset($appInfo, 'webhookVerifyToken', null);
		header('Content-Type: text/plain');
		if ($expected and $mode === 'subscribe'
		and is_string($token) and hash_equals($expected, $token)) {
			echo $challenge;
			exit;
		}
		http_response_code(403);
		exit;
	}

	// =========================================================================
	// Authentication onramps
	//
	// The thing to understand before reading any of this: Facebook Login and
	// Facebook Messenger identify the same human with two DIFFERENT ids, and
	// Meta removed the bridge between them. Login yields an app-scoped id
	// (ASID); Messenger yields a page-scoped id (PSID). The Page-Scoped ID API
	// that used to map one to the other was deprecated in Graph API v7.0 and
	// removed for all versions on 2021-05-05. token_for_business / ids_for_business
	// map a person across APPS in one Business — not login to messaging.
	//
	// So "they connected with Facebook" does NOT mean you can message them.
	// A messageable identity only exists once the person opens a thread, by
	// one of the onramps below. Keep both, and keep them distinct in the model.
	// =========================================================================

	/**
	 * Deep link that drops somebody straight into a Messenger thread with the
	 * Page, carrying a token you will get back on the referral webhook.
	 *
	 * This is the Messenger equivalent of Telegram's t.me/{bot}?start={token},
	 * and of ig.me/m/{username}?ref= on the Instagram side. A referral opens the
	 * 24-hour window, so the bot may speak first.
	 *
	 * Meta explicitly does not guarantee m.me referrals — they can fail for some
	 * Android users and for georestricted Pages — so always keep the paste-a-code
	 * fallback available. The ref accepts only alphanumerics plus - _ and =,
	 * which the default 16-lowercase-letter intent token satisfies.
	 *
	 * @method deepLink
	 * @static
	 * @param {string} [$pageUsername] Defaults to Facebook/deepLink/page config
	 * @param {string} [$ref] e.g. "intent-abc123" or a campaign id
	 * @return {string}
	 */
	static function deepLink($pageUsername = null, $ref = null)
	{
		$page = $pageUsername
			? $pageUsername
			: Q_Config::get('Facebook', 'deepLink', 'page', null);
		if (!$page) {
			return null;
		}
		$url = 'https://m.me/' . rawurlencode($page);
		if ($ref) {
			$url .= '?ref=' . rawurlencode($ref);
		}
		return $url;
	}

	/**
	 * Provision an intent and return the deep link that carries its token.
	 * Mirrors the Telegram plugin's intent- / invite- prefix convention so both
	 * platforms parse the same way.
	 *
	 * @method authenticateLink
	 * @static
	 * @param {array} [$options] page, action, userId
	 * @return {array|null} {url, token, intent}
	 */
	static function authenticateLink($options = array())
	{
		$action = Q::ifset($options, 'action', 'Users/authenticate');
		$intent = Users_Intent::newIntent($action, Q::ifset($options, 'userId', null),
			array('platform' => 'facebook'));
		if (!$intent) {
			return null;
		}
		$prefix = Q_Config::get('Facebook', 'deepLink', 'prefix', 'intent-');
		$ref = $prefix . $intent->token;
		$url = self::deepLink(Q::ifset($options, 'page', null), $ref);
		return array('url' => $url, 'token' => $intent->token, 'intent' => $intent);
	}

	/**
	 * Resolve a ref string from a referral or postback into whatever it points
	 * at, and act on it. Returns the type so the caller can branch.
	 *
	 * @method handleRef
	 * @static
	 * @param {string} $ref As delivered on the webhook
	 * @return {array|null} {type: intent|invite|campaign, token, object}
	 */
	static function handleRef($ref)
	{
		if (!$ref) {
			return null;
		}
		$parts = explode('-', $ref, 2);
		if (count($parts) < 2) {
			// not one of ours — treat the whole string as a campaign id
			return array('type' => 'campaign', 'token' => $ref, 'object' => null);
		}
		list($type, $token) = $parts;
		if ($type === 'intent') {
			$intent = Users_Intent::fromToken($token);
			if ($intent and $intent->isValid()) {
				return array('type' => 'intent', 'token' => $token, 'object' => $intent);
			}
			return null;
		}
		if ($type === 'invite') {
			$invite = Streams_Invite::fromToken($token);
			return $invite
				? array('type' => 'invite', 'token' => $token, 'object' => $invite)
				: null;
		}
		return array('type' => 'campaign', 'token' => $ref, 'object' => null);
	}

	/**
	 * Public profile of somebody who has messaged the Page, by PSID.
	 * This is the counterpart of the Instagram User Profile API and of
	 * Users_ExternalFrom_Telegram::import().
	 *
	 * Note that profile_pic URLs EXPIRE — import the image into a Streams icon
	 * rather than storing the link.
	 *
	 * @method userProfile
	 * @static
	 * @param {string} $appId
	 * @param {string} $psid
	 * @param {array} [$options] fields, userId
	 * @return {array|null}
	 */
	static function userProfile($appId, $psid, $options = array())
	{
		$fields = Q::ifset($options, 'fields',
			'name,first_name,last_name,profile_pic,locale,timezone,gender');
		return self::pageRequest($appId, 'GET', "/$psid?fields=$fields", null, $options);
	}

	/**
	 * Import profile fields for a PSID into Users::$cache['platformUserData'],
	 * so Streams_after_Users_User_saveExecute fills the Streams/user/* streams.
	 * Reads Users/import/facebook config for which fields to take.
	 *
	 * Importing a username can collide with an existing user during
	 * Users_User->beforeSave when Users/username/unique is true, in which case
	 * the username silently becomes null. That is framework behaviour, not a
	 * bug here, but it is why first_name/last_name are the safer defaults.
	 *
	 * @method importProfile
	 * @static
	 * @param {string} $appId
	 * @param {string} $psid
	 * @param {array} [$fieldNames]
	 * @return {array}
	 */
	static function importProfile($appId, $psid, $fieldNames = null)
	{
		$profile = self::userProfile($appId, $psid);
		if (!$profile) {
			return array();
		}
		$fieldNames = $fieldNames
			? $fieldNames
			: Q_Config::get('Users', 'import', 'facebook', array(
				'first_name', 'last_name', 'profile_pic'
			));
		$result = Q::take($profile, $fieldNames);
		Users::$cache['platformUserData'] = array('facebook' => $result);
		return $result;
	}

	/**
	 * Icon URLs for a PSID, shaped for Users::importIcon().
	 * Messenger returns one profile_pic rather than a set of sizes, so every
	 * requested size maps to the same source and Q_Image does the resizing.
	 *
	 * @method userIcon
	 * @static
	 * @param {string} $appId
	 * @param {string} $psid
	 * @param {array} [$sizes]
	 * @return {array} size => url
	 */
	static function userIcon($appId, $psid, $sizes = null)
	{
		$profile = self::userProfile($appId, $psid, array('fields' => 'profile_pic'));
		$url = Q::ifset($profile, 'profile_pic', null);
		if (!$url) {
			return array();
		}
		$sizes = $sizes ? $sizes : Q_Image::getSizes('Users/icon');
		$out = array();
		foreach ($sizes as $size) {
			$out[$size] = $url;
		}
		return $out;
	}

	/**
	 * Reserve an identity for somebody we know only by Page id or handle —
	 * a Page that tagged us, say — so that if they later open a thread the
	 * records join instead of forking into two accounts.
	 *
	 * Deliberately does NOT create a Users_User. Users::futureUser() is built
	 * around email and mobile identifiers, and pushing a platform xid through
	 * it has semantics worth verifying before relying on. A parked
	 * ExternalFrom row with no userId is the conservative equivalent.
	 *
	 * @method reserveIdentity
	 * @static
	 * @param {string} $appId
	 * @param {string} $xid
	 * @param {array} [$extras]
	 * @return {Users_ExternalFrom|null}
	 */
	static function reserveIdentity($appId, $xid, $extras = array())
	{
		if (!$xid) {
			return null;
		}
		$ef = Users_ExternalFrom::select()->where(array(
			'platform' => 'facebook', 'appId' => $appId, 'xid' => $xid
		))->fetchDbRow();
		if ($ef) {
			return $ef;
		}
		$ef = new Users_ExternalFrom();
		$ef->platform = 'facebook';
		$ef->appId = $appId;
		$ef->xid = $xid;
		$ef->userId = '';   // unclaimed
		foreach ($extras as $k => $v) {
			$ef->setExtra($k, $v);
		}
		$ef->save(true);
		return $ef;
	}

	// =========================================================================
	// Messenger Profile — the welcome screen
	//
	// This is a prerequisite, not a nicety. On Instagram the referral parameter
	// is NOT delivered on new conversations unless Icebreakers are configured,
	// so a deep link into a cold thread silently loses its token without this.
	//
	// One endpoint serves both platforms: POST /me/messenger_profile, with
	// ?platform=instagram for Instagram and nothing for Messenger.
	// =========================================================================

	/**
	 * Set Icebreakers — up to four suggested questions shown when somebody
	 * opens a new thread. Tapping one delivers a messaging_postbacks event
	 * carrying your payload AND the ref from the deep link.
	 *
	 * Uses the localized format; the older flat format is being deprecated.
	 *
	 * Note the profile precedence order Meta applies on a Page:
	 *   1. API Icebreakers  2. Get Started button  3. Page Inbox custom questions
	 * They are incompatible, so setting Icebreakers overrides Get Started.
	 *
	 * @method setIceBreakers
	 * @static
	 * @param {string} $appId
	 * @param {array} $questions Either array('Question' => 'PAYLOAD', ...) or a
	 *  list of array('question' => ..., 'payload' => ...). Max 4.
	 * @param {array} [$options] platform ("instagram" or "messenger"), locale, userId
	 * @return {array|null}
	 */
	static function setIceBreakers($appId, $questions, $options = array())
	{
		$calls = array();
		foreach ($questions as $k => $v) {
			if (is_array($v)) {
				$calls[] = array(
					'question' => Q::ifset($v, 'question', ''),
					'payload' => (string)Q::ifset($v, 'payload', '')
				);
				continue;
			}
			$calls[] = array('question' => is_int($k) ? $v : $k, 'payload' => (string)$v);
		}
		if (count($calls) > 4) {
			// Meta accepts at most four and rejects the whole call otherwise
			$calls = array_slice($calls, 0, 4);
		}
		$params = array('ice_breakers' => array(array(
			'call_to_actions' => $calls,
			'locale' => Q::ifset($options, 'locale', 'default')
		)));
		return self::messengerProfile($appId, 'POST', $params, $options);
	}

	/**
	 * Set the Get Started button payload — the Messenger welcome screen.
	 * Messenger only; Instagram has no equivalent and uses Icebreakers instead.
	 *
	 * Tapping it delivers messaging_postbacks carrying your payload and, for a
	 * NEW conversation, the ref from the m.me link. That is the one tap between
	 * a cold visitor and an open messaging window.
	 *
	 * Not supported inside the Facebook app's in-app browser.
	 *
	 * @method setGetStarted
	 * @static
	 * @param {string} $appId
	 * @param {string} [$payload="GET_STARTED"]
	 * @param {array} [$options]
	 * @return {array|null}
	 */
	static function setGetStarted($appId, $payload = 'GET_STARTED', $options = array())
	{
		return self::messengerProfile($appId, 'POST',
			array('get_started' => array('payload' => $payload)),
			array_merge($options, array('platform' => 'messenger')));
	}

	/**
	 * Set the greeting shown on the Messenger welcome screen, before anyone has
	 * said anything. Supports {{user_first_name}} and friends.
	 * Messenger only.
	 *
	 * @method setGreeting
	 * @static
	 * @param {string|array} $text A string, or array of locale => text
	 * @param {string} $appId
	 * @return {array|null}
	 */
	static function setGreeting($appId, $text, $options = array())
	{
		$greeting = array();
		if (is_string($text)) {
			$greeting[] = array('locale' => 'default', 'text' => $text);
		} else {
			foreach ($text as $locale => $t) {
				$greeting[] = array('locale' => $locale, 'text' => $t);
			}
		}
		return self::messengerProfile($appId, 'POST', array('greeting' => $greeting),
			array_merge($options, array('platform' => 'messenger')));
	}

	/**
	 * Set the persistent menu — always-available actions in the thread.
	 * @method setPersistentMenu
	 * @static
	 * @param {string} $appId
	 * @param {array} $items array('Label' => 'PAYLOAD') or full call_to_actions
	 * @param {array} [$options] platform, locale, composerInputDisabled
	 * @return {array|null}
	 */
	static function setPersistentMenu($appId, $items, $options = array())
	{
		$calls = array();
		foreach ($items as $k => $v) {
			if (is_array($v)) {
				$calls[] = $v;
				continue;
			}
			$calls[] = array(
				'type' => 'postback',
				'title' => is_int($k) ? $v : $k,
				'payload' => (string)$v
			);
		}
		$menu = array(array(
			'locale' => Q::ifset($options, 'locale', 'default'),
			'composer_input_disabled' => !empty($options['composerInputDisabled']),
			'call_to_actions' => $calls
		));
		return self::messengerProfile($appId, 'POST',
			array('persistent_menu' => $menu), $options);
	}

	/**
	 * Read back what is currently configured.
	 * @method getMessengerProfile
	 * @static
	 * @param {string} $appId
	 * @param {array} [$fields] defaults to the four that matter
	 * @param {array} [$options] platform
	 * @return {array|null}
	 */
	static function getMessengerProfile($appId, $fields = null, $options = array())
	{
		$fields = $fields ? $fields
			: array('ice_breakers', 'get_started', 'greeting', 'persistent_menu');
		return self::messengerProfile($appId, 'GET',
			array('fields' => implode(',', $fields)), $options);
	}

	/**
	 * Delete profile properties.
	 * @method deleteMessengerProfile
	 * @static
	 * @param {string} $appId
	 * @param {array} $fields e.g. array('ice_breakers')
	 * @param {array} [$options] platform
	 * @return {array|null}
	 */
	static function deleteMessengerProfile($appId, $fields, $options = array())
	{
		return self::messengerProfile($appId, 'DELETE',
			array('fields' => $fields), $options);
	}

	/**
	 * One endpoint, two platforms. Instagram adds ?platform=instagram.
	 *
	 * Rate limited by Meta to 10 calls per 10 minutes per Page, so this is
	 * setup-time configuration rather than something to call per request.
	 *
	 * @method messengerProfile
	 * @static
	 * @protected
	 */
	protected static function messengerProfile($appId, $method, $params, $options = array())
	{
		$platform = Q::ifset($options, 'platform', 'messenger');
		$url = '/me/messenger_profile';
		if ($platform === 'instagram') {
			$url .= '?platform=instagram';
			$params['platform'] = 'instagram';
		}
		if ($method === 'GET' and !empty($params['fields'])) {
			$url .= (strpos($url, '?') === false ? '?' : '&')
				. 'fields=' . urlencode($params['fields']);
			$params = null;
		}
		return self::pageRequest($appId, $method, $url, $params, $options);
	}

	// =====================================================================
	// Q_Links extensions — registered via Q/Links config in plugin.json.
	// Called by Q_Links::__callStatic when application code writes
	// Q_Links::messengerDM($page, $ref), etc. Each mirrors its JS
	// counterpart in Facebook.js so server-built and client-built links
	// are byte-identical (matters for QR codes and emails).
	// =====================================================================

	/**
	 * @method instagramDMLink
	 * @static
	 * @param {string} $username Handle without the "@"
	 * @param {string} [$ref]
	 * @return {string|null}
	 */
	static function instagramDMLink($username, $ref = null)
	{
		if (!$username) {
			return null;
		}
		$url = 'https://ig.me/m/' . rawurlencode(ltrim($username, '@'));
		return $ref ? $url . '?ref=' . rawurlencode($ref) : $url;
	}

	/**
	 * @method messengerDMLink
	 * @static
	 * @param {string} $page Page username or numeric id
	 * @param {string} [$ref]
	 * @return {string|null}
	 */
	static function messengerDMLink($page, $ref = null)
	{
		if (!$page) {
			return null;
		}
		$url = 'https://m.me/' . rawurlencode(ltrim($page, '@'));
		return $ref ? $url . '?ref=' . rawurlencode($ref) : $url;
	}

	/**
	 * @method whatsAppBusinessLink
	 * @static
	 * @param {string} $phoneNumber International format, digits only
	 * @param {string} [$text] Prefilled body
	 * @return {string|null}
	 */
	static function whatsAppBusinessLink($phoneNumber, $text = null)
	{
		if (!$phoneNumber) {
			return null;
		}
		$digits = preg_replace('/[^0-9]/', '', $phoneNumber);
		$url = 'https://wa.me/' . $digits;
		return $text ? $url . '?text=' . rawurlencode($text) : $url;
	}

	/**
	 * @method instagramLink
	 * @static
	 * @param {string} [$target]
	 * @param {array} [$options] type, username, app
	 * @return {string}
	 */
	static function instagramLink($target = null, $options = array())
	{
		$type = Q::ifset($options, 'type', 'profile');
		$t = ltrim((string)$target, '@');
		if (!empty($options['app'])) {
			switch ($type) {
				case 'p': case 'reel': case 'tv':
					return 'instagram://media?id=' . rawurlencode($t);
				case 'tag':
					return 'instagram://tag?name=' . rawurlencode($t);
				default:
					return 'instagram://user?username=' . rawurlencode($t);
			}
		}
		switch ($type) {
			case 'p': case 'reel': case 'tv':
				return 'https://www.instagram.com/' . $type . '/' . rawurlencode($t) . '/';
			case 'tag':
				return 'https://www.instagram.com/explore/tags/' . rawurlencode($t) . '/';
			case 'stories':
				return 'https://www.instagram.com/stories/'
					. rawurlencode(ltrim(Q::ifset($options, 'username', ''), '@'))
					. '/' . rawurlencode($t) . '/';
			default:
				return 'https://www.instagram.com/' . rawurlencode($t) . '/';
		}
	}

	/**
	 * @method facebookLink
	 * @static
	 * @param {string} $target
	 * @param {array} [$options] type, app
	 * @return {string}
	 */
	static function facebookLink($target, $options = array())
	{
		$type = Q::ifset($options, 'type', 'profile');
		$t = (string)$target;
		if (!empty($options['app'])) {
			switch ($type) {
				case 'group': return 'fb://group/' . rawurlencode($t);
				case 'event': return 'fb://event/' . rawurlencode($t);
				default: return 'fb://page/' . rawurlencode($t);
			}
		}
		switch ($type) {
			case 'post':
				$parts = explode('_', $t);
				return count($parts) === 2
					? 'https://www.facebook.com/' . rawurlencode($parts[0])
						. '/posts/' . rawurlencode($parts[1])
					: 'https://www.facebook.com/' . rawurlencode($t);
			case 'group': return 'https://www.facebook.com/groups/' . rawurlencode($t);
			case 'event': return 'https://www.facebook.com/events/' . rawurlencode($t);
			default: return 'https://www.facebook.com/' . rawurlencode($t);
		}
	}

	/**
	 * @method facebookShareLink
	 * @static
	 * @param {string} $url
	 * @param {array} [$options] hashtag, quote
	 * @return {string}
	 */
	static function facebookShareLink($url, $options = array())
	{
		$params = array('u=' . rawurlencode($url));
		if (!empty($options['hashtag'])) {
			$params[] = 'hashtag=' . rawurlencode($options['hashtag']);
		}
		if (!empty($options['quote'])) {
			$params[] = 'quote=' . rawurlencode($options['quote']);
		}
		return 'https://www.facebook.com/sharer/sharer.php?' . implode('&', $params);
	}

	/**
	 * @method threadsLink
	 * @static
	 * @param {string} [$target]
	 * @param {array} [$options] type, text
	 * @return {string}
	 */
	static function threadsLink($target = null, $options = array())
	{
		$type = Q::ifset($options, 'type', 'profile');
		$t = ltrim((string)$target, '@');
		if ($type === 'intent') {
			return 'https://www.threads.net/intent/post?text='
				. rawurlencode(Q::ifset($options, 'text', ''));
		}
		if ($type === 'post') {
			return 'https://www.threads.net/t/' . rawurlencode($t);
		}
		return 'https://www.threads.net/@' . rawurlencode($t);
	}
}
