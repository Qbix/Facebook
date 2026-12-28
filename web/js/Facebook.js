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
		emoji: '🔗',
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

// ═══════════════════════════════════════════════════════════════════
// Users.Facebook — SDK init, login status, auth response.
// Moved here from Users.js so Users doesn't depend on Facebook.
// ═══════════════════════════════════════════════════════════════════

Users.Facebook = Q.Method.define({

	usingPlatforms: null,
	me: {},
	type: 'web',
	accessToken: null,
	appId: null,
	scheme: null,
	scope: 'email',

	getLoginStatus: new Q.Method(),
	disconnect: new Q.Method(),
	doLogin: new Q.Method(),
	login: new Q.Method(),

	/**
	 * Initialize Facebook environment and detect login mode.
	 */
	construct: function () {
		Users.Facebook.appId = Q.getObject(
			['facebook', Q.info.app, 'appId'],
			Users.apps
		);
		if (!Q.info.isCordova) {
			return;
		}
		Users.Facebook.scheme = Q.getObject(
			[Q.info.platform, Q.info.app, 'scheme'],
			Users.apps
		);
		if (Users.Facebook.scheme) {
			Users.Facebook.scheme =
				Users.Facebook.scheme.replace('://', '');
		}
		Users.Facebook.type = 'oauth';
		if (Q.info.platform === 'ios') {
			window.appAvailability &&
			appAvailability.check('fb://', function () {
				Users.Facebook.type = 'native';
			});
		} else {
			window.appAvailability &&
			appAvailability.check(
				'com.facebook.katana',
				function () { Users.Facebook.type = 'native'; },
				function () {
					appAvailability.check(
						'com.facebook.lite',
						function () { Users.Facebook.type = 'native'; }
					);
				}
			);
		}
	},

	getAuthResponse: function () {
		switch (Users.Facebook.type) {
			case 'web':
				return window.FB
					? window.FB.getAuthResponse()
					: null;
			case 'native':
			case 'oauth':
				return {
					status: 'connected',
					authResponse: {
						accessToken: Users.Facebook.accessToken || '',
						expiresIn: 4400,
						signedRequest: '',
						userID: Users.Facebook.me.id || ''
					}
				};
		}
	},

	getAccessToken: function () {
		switch (Users.Facebook.type) {
			case 'web':
				return window.FB
					? window.FB.getAccessToken()
					: '';
			case 'native':
				return facebookConnectPlugin.getAccessToken();
			case 'oauth':
				return Users.Facebook.accessToken || '';
		}
	}

}, "{{Facebook}}/js/methods/Facebook",
function () {
	// doLogin() and friends take part in Users.login, and need its state
	return [Users, Users.priv];
});

// without this, Users looks for authenticate/facebook.js in its own folder
Users.beforeDefineAuthenticateMethods.add(function (authenticate) {
	authenticate.facebook = new Q.Method({}, {
		customPath: '{{Facebook}}/js/methods/Users/authenticate/facebook.js'
	});
}, 'Facebook');

// Users.init.facebook — load the FB SDK and call FB.init()
Users.init.facebook = function (callback, options) {
	var appId = (options && options.appId) || Q.info.app;
	var platformAppId = Q.getObject(['facebook', appId, 'appId'], Users.apps) || appId;
	if (!platformAppId) {
		throw new Q.Error("Users.init.facebook: missing facebook app info for '" + appId + "'");
	}
	if (Users.init.facebook.completed[Q.info.app]) {
		callback && callback();
		return;
	}
	function _init() {
		if (!Users.init.facebook.completed[appId] && platformAppId) {
			if (window.FB) {
				window.FB.init(Q.extend({
					version: 'v8.0',
					status: true,
					cookie: true,
					oauth: true,
					xfbml: true
				}, Users.init.facebook.options, options, {
					appId: platformAppId
				}));
				Users.init.facebook.onInit.handle(Users, window.FB, [appId]);
			}
		}
		Users.init.facebook.completed[appId] = true;
		Q.handle(callback);
	}
	if (!$('#fb-root').length) {
		$('body').prepend($('<div id="fb-root"></div>'));
	}
	Q.addScript(
		'https://connect.facebook.net/en_US/sdk.js',
		_init,
		{
			onError: function () {
				Q.handle(callback, null, [true]);
				console.log("Couldn't load script:", this, arguments);
			}
		}
	);
};
Users.init.facebook.completed = {};
Users.init.facebook.options = { frictionlessRequests: true };
Users.init.facebook.onInit = new Q.Event();

Users.init.facebook.ready = function (appId, callback) {
	if (typeof appId === 'function') {
		callback = appId;
		appId = Q.info.app;
	}
	if (Users.init.facebook.completed[appId]) {
		_proceed();
	} else {
		Users.init.facebook.onInit.set(_proceed, "Users.init.facebook.ready");
	}
	function _proceed() {
		if (Users.Facebook.getAccessToken()) {
			callback();
		} else {
			Users.Facebook.getLoginStatus(function (response) {
				callback();
			});
		}
	}
};

// Users.facebookDialog and Users.scope — loaded on demand from Facebook plugin
Users.facebookDialog = new Q.Method({}, {
	customPath: '{{Facebook}}/js/methods/facebookDialog.js'
});
Users.scope = new Q.Method({}, {
	customPath: '{{Facebook}}/js/methods/Users/scope.js'
});

// Users.disconnect.facebook — alias to Facebook.disconnect
Users.disconnect = Users.disconnect || {};
Users.disconnect.facebook = Users.Facebook.disconnect;

// Register the facebook login handler so Users.login({ using: 'facebook' }) works
if (Users.login) {
	Users.login.handlers = Users.login.handlers || {};
	Users.login.handlers.facebook = function (o, _authenticate, _onCancel) {
		var appId = (o.appIds && o.appIds.facebook) || Q.info.app;
		var inDialog = !!$('#Users_login_step1_form').length;
		Users.init.facebook(function () {
			Users.Facebook.usingPlatforms = o.usingPlatforms || { facebook: appId };
			Users.Facebook.login(function (response) {
				if (!response.authResponse) {
					// in the dialog the person can simply choose another way
					inDialog || _onCancel();
					return;
				}
				if (inDialog) {
					return; // Users.Facebook.doLogin() takes it from here
				}
				if (Q.isEmpty(o.scope)) {
					_authenticate('facebook');
					return;
				}
				Users.scope('facebook', function (scope, checked) {
					if (!scope) {
						_onCancel(null);
						return;
					}
					for (var i = 0; i < checked.length; ++i) {
						if (!checked[i]) {
							_onCancel(o, scope);
							return;
						}
					}
					_authenticate('facebook');
				}, {
					check: o.scope
				});
			});
		}, {
			appId: appId
		});
	};
	// load the SDK ahead of the click, so popup blockers allow the login window
	Users.login.handlers.facebook.preload = function () {
		Q.addScript('https://connect.facebook.net/en_US/sdk.js');
	};
}

// Construct on ready
Q.onReady.add(function () {
	Users.Facebook.construct();
}, 'Facebook');

// Add facebook login text for the login dialog
Q.text.Users = Q.text.Users || {};
Q.text.Users.login = Q.text.Users.login || {};
Q.text.Users.login.facebook = Q.text.Users.login.facebook || {
	src: null,
	noEmail: "Your facebook account is missing a confirmed email address. Simply log in the native way.",
	alt: "log in with facebook"
};

})(Q, Q.jQuery);
