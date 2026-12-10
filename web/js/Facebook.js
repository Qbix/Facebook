(function (Q, $) {
var Users = Q.Users;
var FB = Q.Facebook = Q.plugins.Facebook = {};

/**
 * Deep links into a Messenger or Instagram Direct thread, carrying a ref that
 * comes back on the referral webhook. This is the Meta equivalent of Telegram's
 * t.me/{bot}?start={token}.
 *
 * Neither platform supports PREFILLED TEXT — ref is metadata, not a composed
 * message. The products that claim to prefill are third-party redirect layers.
 * Instagram deep links are not officially supported on Instagram Web, and Meta
 * does not guarantee m.me referrals at all, so always keep the paste-a-code
 * fallback reachable.
 */
Q.Links.messengerDM = function (page, ref) {
	if (!page) { return null; }
	return 'https://m.me/' + encodeURIComponent(page)
		+ (ref ? '?ref=' + encodeURIComponent(ref) : '');
};

Q.Links.instagramDM = function (username, ref) {
	if (!username) { return null; }
	return 'https://ig.me/m/' + encodeURIComponent(String(username).replace(/^@/, ''))
		+ (ref ? '?ref=' + encodeURIComponent(ref) : '');
};

Q.Links.whatsAppBusiness = function (phoneNumber, text) {
	if (!phoneNumber) { return null; }
	var url = 'https://wa.me/' + String(phoneNumber).replace(/[^0-9]/g, '');
	return text ? url + '?text=' + encodeURIComponent(text) : url;
};

Q.Links.instagram = function (target, options) {
	options = options || {};
	var type = options.type || 'profile';
	var t = String(target || '').replace(/^@/, '');
	if (options.app) {
		switch (type) {
			case 'p': case 'reel': case 'tv':
				return 'instagram://media?id=' + encodeURIComponent(t);
			case 'tag':
				return 'instagram://tag?name=' + encodeURIComponent(t);
			default:
				return 'instagram://user?username=' + encodeURIComponent(t);
		}
	}
	switch (type) {
		case 'p': case 'reel': case 'tv':
			return 'https://www.instagram.com/' + type + '/' + encodeURIComponent(t) + '/';
		case 'tag':
			return 'https://www.instagram.com/explore/tags/' + encodeURIComponent(t) + '/';
		case 'stories':
			return 'https://www.instagram.com/stories/'
				+ encodeURIComponent(String(options.username || '').replace(/^@/, ''))
				+ '/' + encodeURIComponent(t) + '/';
		default:
			return 'https://www.instagram.com/' + encodeURIComponent(t) + '/';
	}
};

Q.Links.facebook = function (target, options) {
	options = options || {};
	var type = options.type || 'profile';
	var t = String(target || '');
	if (options.app) {
		switch (type) {
			case 'group': return 'fb://group/' + encodeURIComponent(t);
			case 'event': return 'fb://event/' + encodeURIComponent(t);
			default: return 'fb://page/' + encodeURIComponent(t);
		}
	}
	switch (type) {
		case 'post':
			var parts = t.split('_');
			return parts.length === 2
				? 'https://www.facebook.com/' + encodeURIComponent(parts[0])
					+ '/posts/' + encodeURIComponent(parts[1])
				: 'https://www.facebook.com/' + encodeURIComponent(t);
		case 'group': return 'https://www.facebook.com/groups/' + encodeURIComponent(t);
		case 'event': return 'https://www.facebook.com/events/' + encodeURIComponent(t);
		default: return 'https://www.facebook.com/' + encodeURIComponent(t);
	}
};

Q.Links.facebookShare = function (url, options) {
	options = options || {};
	var params = ['u=' + encodeURIComponent(url || '')];
	if (options.hashtag) {
		params.push('hashtag=' + encodeURIComponent(options.hashtag));
	}
	if (options.quote) {
		params.push('quote=' + encodeURIComponent(options.quote));
	}
	return 'https://www.facebook.com/sharer/sharer.php?' + params.join('&');
};

Q.Links.threads = function (target, options) {
	options = options || {};
	var t = String(target || '').replace(/^@/, '');
	if (options.type === 'intent') {
		return 'https://www.threads.net/intent/post?text='
			+ encodeURIComponent(options.text || '');
	}
	if (options.type === 'post') {
		return 'https://www.threads.net/t/' + encodeURIComponent(t);
	}
	return 'https://www.threads.net/@' + encodeURIComponent(t);
};

/**
 * Start an authentication through a Messenger thread.
 *
 * Provisions a Users.Intent, opens the deep link so the person lands in a
 * thread with the Page, and resolves when the bot has matched the token and
 * completed the intent — at which point this tab is logged in.
 *
 * Falls back to a copy-the-code dialog when there is no deep link to open,
 * which is the case on desktop web and whenever the referral doesn't fire.
 *
 * @method authenticate
 * @param {Object} [options]
 * @param {String} [options.page] Page username; defaults to config
 * @param {String} [options.platform="facebook"] or "instagram"
 * @param {Function} [options.onSuccess]
 */
FB.authenticate = function (options) {
	options = options || {};
	var platform = options.platform || 'facebook';
	var appId = options.appId || Q.info.app;
	var page = options.page
		|| Q.getObject(['Facebook', 'deepLink', 'page'], Q.plugins)
		|| Q.getObject(['Instagram', 'deepLink', 'handle'], Q.plugins);

	Users.Intent.provision('Users/authenticate', platform, appId, function (slots) {
		if (!slots || !slots.token) {
			return Q.handle(options.onFailure, FB,
				[new Error('Facebook.authenticate: could not provision an intent')]);
		}
		var ref = 'intent-' + slots.token;
		var url = (platform === 'instagram')
			? Q.Links.instagramDM(page, ref)
			: Q.Links.messengerDM(page, ref);

		// Listen for the bot completing the intent, whichever route they took
		Users.Intent.onCompleted(platform).set(function () {
			Q.handle(options.onSuccess, FB, arguments);
		}, 'Facebook.authenticate');

		if (url && Q.info.isMobile) {
			window.location.href = url;
			return;
		}
		FB.showCodeDialog(ref, url, options);
	});
};

/**
 * The fallback: show the code with a copy button and instructions above it.
 * Used on desktop, and whenever a referral can't be relied on.
 * @method showCodeDialog
 */
FB.showCodeDialog = function (ref, url, options) {
	options = options || {};
	var text = Q.getObject('text.connect', FB) || {};
	var $content = $('<div class="Facebook_connect" />');
	$('<p />').text(text.Instructions
		|| 'Send us this code in a message, and we\'ll connect your account.')
		.appendTo($content);
	var $code = $('<div class="Facebook_connect_code" />').text(ref).appendTo($content);
	$('<button type="button" class="Facebook_connect_copy" />')
		.text(text.Copy || 'Copy code')
		.on('click', function () {
			Q.Clipboard.copy(ref);
			$(this).text(text.Copied || 'Copied');
		})
		.appendTo($content);
	if (url) {
		$('<a class="Facebook_connect_open" target="_blank" />')
			.attr('href', url)
			.text(text.Open || 'Open the chat')
			.appendTo($content);
	}
	Q.Dialogs.push({
		title: text.Title || 'Connect your account',
		content: $content,
		onClose: options.onClose
	});
};

Q.Tool.define({
	"Facebook/connect": {
		js: "{{Facebook}}/js/tools/connect.js",
		css: "{{Facebook}}/css/tools/connect.css",
		text: ["Facebook/content"]
	}
});

})(Q, Q.jQuery);
