# Facebook Plugin (proposed)

Facebook Pages for Qbix: tagged posts, comments, lead ads and Messenger.

**Nothing here has been applied to the Users or Instagram plugins.** This is the destination plugin plus the diffs that would get you there. Read MOVES.md first — it lists the file moves, the couplings, and what breaks.

## The one architectural decision

**Instagram depends on Facebook, not the reverse.** Instagram's Graph API surfaces run over `graph.facebook.com`, authenticate through Facebook Login for Business, and need a linked Facebook Page — the lighter Instagram Login path cannot read tags or business_discovery at all. So Facebook is the base layer.

Today that dependency runs backwards: `Facebook::pageRequest()` calls `Instagram::userExternalFrom()`. Inverting it is the substance of the refactor; everything else is moving files.

## What's in this package

| Path | State |
|---|---|
| `classes/Facebook.php` | **Written.** Ported from the Instagram plugin and decoupled — no Instagram references. Owns `userExternalFrom`, `importImageFor`, webhook signature and challenge. |
| `handlers/Facebook/webhook/post.php` | **Written.** Page events only, pure event dispatch. |
| `handlers/Facebook/before/Q_objects.php` | **Written.** GET verification handshake. |
| `config/plugin.json` | **Written.** Route, CSP, scopes, permission map. |
| `scripts/Facebook/1.0-attributes.php` | **Written.** Migrates `instagram*` stream attributes to `platform*`. |
| `patches/users.patch` | **Generated, not applied.** |
| `patches/instagram.patch` | **Generated, not applied.** |
| `MOVES.md` | The `git mv` list and coupling analysis. |
| `classes/Users/ExternalFrom/Facebook.php` | **Empty — moves from Users.** |
| `classes/Facebook/` (vendored SDK) | **Empty — moves from Users**, ~6,000 lines. |
| `web/js/Facebook.js` | **Not written** — `Users.init.facebook` moves here, ~180 lines. |

The empty directories are deliberate: those files should be `git mv`d so history follows them, not copied.

## Authentication: two identities, no bridge

For the cross-platform view — Messenger alongside Instagram and Telegram, notification behaviour, refs and attribution, and what Qbix already automates — see **Onboarding.md**, shipped alongside this file.

Start here, because it constrains everything else.

**Facebook Login and Facebook Messenger identify the same human with two different ids, and Meta removed the bridge.** Login yields an app-scoped id (ASID); Messenger yields a page-scoped id (PSID). The Page-Scoped ID API that mapped one to the other was deprecated in Graph API v7.0 and removed for all versions on 5 May 2021. `token_for_business` and `ids_for_business` map a person across *apps within one Business* — not from a login to a messaging thread.

So "connect with Facebook" gives you an account and **no way to message them**. That is the platform, not a gap in this plugin. The old app-to-user notifications route (`/{user-id}/notifications`) was a games-era API and has long been deprecated, so it is not a way around it either.

A messageable identity exists only once the person opens a thread. Which means Facebook needs exactly the same onramps as Instagram, and `Users.login({using: 'native,facebook'})` stays what it always was: identity, not reach. Keep both, and keep them distinct in the model — an `ExternalFrom` row from login and one from messaging are not interchangeable.

### The onramps, least friction first

**1. Deep link with an intent token — one tap.**

```
m.me/{page}?ref=intent-{token}
```

Structurally identical to Telegram's `t.me/{bot}?start={token}`, down to the `intent-` / `invite-` prefix convention, so `Facebook::handleRef()` parses what `Users_ExternalFrom_Telegram::authenticate()` parses. A referral **opens the 24-hour window**, so the bot may speak first.

```php
$link = Facebook::authenticateLink(array('page' => 'hebrewsapp'));
// → {url: "https://m.me/hebrewsapp?ref=intent-a7k2m9x4...", token, intent}
```

The webhook resolves it automatically: `handleRef()` on the incoming `ref`, then `accept()` and `complete()` on the intent, and the browser tab that provisioned it is logged in over the socket.

A QR code encoding that URL works with the native camera. So a poster, a card, or a screen at an event is a one-tap signup.

Meta's caveats, which are why the fallback below still exists: `ref` accepts only alphanumerics plus `-`, `_` and `=` (the default 16-lowercase-letter intent token is fine); and Meta **explicitly does not guarantee** m.me referrals — they can fail for some Android users and for georestricted Pages.

**2. Comment on a Page post — one word typed.** The only path where the app can initiate contact with a stranger. `Facebook::privateReplyToComment()` is allowed once per comment within 7 days and **bypasses the 24-hour window**, so the comment itself is the permission. The DM then carries a link with the intent token.

**3. Site-initiated.** `Q.Facebook.authenticate()` provisions the intent, and on mobile opens the deep link. On desktop — and whenever a referral can't be relied on — it falls back to `showCodeDialog()`: instructions above, the code with a one-tap copy button below. The bot matches the pasted token. Same fallback shape as Telegram.

There is **no prefilled-text parameter** on `m.me` or `ig.me`; `ref` is metadata, not a composed message. The products that advertise prefill are third-party redirect layers.

**4. A Page tags you — zero effort, no reachability.** `/{page-id}/tagged` returns the tagging Page or person, not a PSID. No bot can reach them. `Facebook::reserveIdentity()` parks an unclaimed `ExternalFrom` row so that if they later open a thread, the records join rather than forking into two accounts.

**5. Instant form ad.** Email and phone, no thread. Reachable by mail forever, by DM never.

### Profile import

Once you have a PSID:

```php
Facebook::userProfile($appId, $psid);          // name, first/last, profile_pic, locale, timezone
Facebook::importProfile($appId, $psid);        // fills Users::$cache['platformUserData']
Facebook::userIcon($appId, $psid, $sizes);     // shaped for Users::importIcon()
```

Same wiring as `Users_ExternalFrom_Telegram::import()` and `->icon()`, so `Streams_after_Users_User_saveExecute` populates the `Streams/user/*` streams. Fields come from `Users/import/facebook` config.

Two details worth not rediscovering. `profile_pic` URLs **expire**, so import the image into a Streams icon rather than storing the link. And importing a username can collide with an existing user during `Users_User->beforeSave` when `Users/username/unique` is true, silently nulling it — which is why `first_name`/`last_name` are the defaults here.

### Existing Facebook login keeps working

Nothing above replaces it. `Users_ExternalFrom_Facebook::authenticate()`, the `login/facebook` route, `Users.init.facebook` and the Safari iframe auth payload all move to this plugin unchanged — see MOVES.md. The two hook handlers this plugin ships, `Users_identifierType` and `Users_metas`, exist purely to receive what `patches/users.patch` removes from core, so behaviour is identical before and after.

## What "the ref" actually is, and what it is not

I was loose about this earlier, and the precision changes what you can build.

**The ref is a query parameter you put on the link.** `?ref=whatever`. When the person enters the thread, Meta hands that exact string back to your webhook. Nothing else about it is magic.

Its value is in *where* it comes back: over an authenticated webhook, signed with `X-Hub-Signature-256` using your app secret. So it is a genuinely secure channel in the same sense Telegram's `?start=` is — you put a token in the link, you get that token back from a source you can verify, and nothing in between can forge it. That is why an intent token can ride on it safely.

```php
// server: mint a token, put it in a link
$link = Facebook::authenticateLink(array('page' => 'hebrewsapp'));
// → https://m.me/hebrewsapp?ref=intent-a7k2m9x4qp3nzv18

// they tap. later, on the webhook:
// { "referral": { "ref": "intent-a7k2m9x4qp3nzv18", "source": "SHORTLINK", "type": "OPEN_THREAD" } }
$resolved = Facebook::handleRef($ref);   // → the Users_Intent, verified
```

### The welcome screen is a prerequisite

Before any deep link works into a *cold* thread, the welcome screen has to be configured. On Instagram this is strictly required — Meta does not deliver the referral parameter on new conversations without Icebreakers — and on Messenger the Get Started button is the one tap that carries the ref.

One endpoint serves both: `POST /me/messenger_profile`, with `?platform=instagram` for Instagram and nothing for Messenger.

```php
// Messenger
Facebook::setGetStarted($appId, 'GET_STARTED');
Facebook::setGreeting($appId, 'Hi {{user_first_name}} — ask us anything about Sunday.');
Facebook::setIceBreakers($appId, array(
    'When is the next event?' => 'EV_NEXT',
    'How do I join?'          => 'JOIN'
));
Facebook::setPersistentMenu($appId, array('Upcoming events' => 'EVENTS'));

// Instagram — same methods, one option
Facebook::setIceBreakers($appId, $questions, array('platform' => 'instagram'));

Facebook::getMessengerProfile($appId);                       // read it all back
Facebook::deleteMessengerProfile($appId, array('greeting'));
```

**A precedence trap.** Meta says Icebreakers and the Get Started button are incompatible, and applies this order: API Icebreakers, then the Get Started button, then custom questions set in the Page Inbox UI. So setting Icebreakers on a Page **overrides** Get Started. Since the Messenger docs describe the ref arriving via the Get Started postback, whether it also rides on an Icebreaker tap on Messenger is the one thing here I could not settle from the documentation — worth a live test before relying on Icebreakers alone on the Facebook side. On Instagram it is documented and clear: the Icebreaker postback carries the ref.

Four questions maximum, and Meta rejects the whole call if you send more, so `setIceBreakers` truncates. The endpoint is rate limited to **10 calls per 10 minutes per Page** — setup-time configuration, not per-request. Subscribe to `messaging_postbacks` or the taps go nowhere. Get Started is **not supported in the Facebook app's in-app browser**. And in Development Mode, or with Standard Access, the welcome screen is only visible to people with a role on the app, so a tester without a role sees nothing and reports it broken.

### Can the bot really speak first?

Nearly, and the nuance matters. **The person has to tap your link** — that tap is the opt-in. What you get is that a referral opens or resets the 24-hour standard messaging window, so you may send a free-form message without waiting for them to type anything.

Meta's `messaging_referrals` reference settles the ambiguity: that event fires *when the user already has a thread with the bot*, and new threads are tracked through the postback event instead.

- **Returning contact:** the tap alone sends `messaging_referrals`, resets the window, and the bot writes first with nothing required of them. Fully zero-touch.
- **New contact, Messenger:** the ref arrives on `messaging_postbacks` after they tap Get Started. One tap, no typing.
- **New contact, Instagram:** they tap an Icebreaker (ref on `messaging_postbacks`) or send via the composer (ref on `messages`). Requires Icebreakers configured, as above.

So: **tap your link, one tap, then the bot may open.** Not "the bot can DM anyone."

The second touch then costs nothing. Once somebody has a thread, every later link into it is zero-tap. That argues for spending the first touch cheaply — a low-stakes ask that just gets a thread open — so every campaign after it lands in the frictionless case.

Messenger also auto-inserts *"You have entered this conversation by following a link. We've let PAGE-NAME know you're here."*, so the platform itself explains the arrival and the bot speaking first reads as less abrupt.

### Where this beats a comment prompt, and where it doesn't

A deep link is one tap and lands them in a thread with a token attached. A comment is one word typed, no link needed, and works in the one place Meta refuses to make links clickable: a post caption.

That divides the labour cleanly. **Use a deep link wherever a link is tappable** — a QR on a poster or screen, a bio link, an ad, an email, a website button. **Use a comment prompt inside post captions and Reels**, where a link cannot be tapped, and let `privateReplyToComment` carry the link into the DM instead.

Which is what I meant by the comment step being skippable: if you are already printing a QR, the QR can encode the `ig.me` or `m.me` link directly and drop them straight into a thread. Telling people to comment a keyword in that situation adds a step for nothing.

### Worked example: one campaign, three surfaces

```php
$trackerId = 'hebrews/sunday-2026-09';

// 1. Poster and on-screen QR — a link is tappable, so use one
$auth = Facebook::authenticateLink(array('page' => 'hebrewsapp'));
$qrUrl = $auth['url'];       // m.me/hebrewsapp?ref=intent-...

// 2. Ad — same mechanism, but ref carries the campaign so it joins with Metrics
//    (set the ad's ref field to $trackerId in Ads Manager or the Marketing API)

// 3. Post caption, where no link is tappable — ask for a comment instead
//    "Comment SUNDAY and we'll send you the details"
```

```php
// handlers/YourApp/after/Facebook_webhook_referral.php
function YourApp_after_Facebook_webhook_referral($params)
{
    $resolved = Q::ifset($params, 'resolved', null);
    if ($resolved and $resolved['type'] === 'campaign') {
        // came from an ad or a tracked link — attribute it
        Metrics_Hit::register('facebook/thread-opened', $resolved['token']);
    }
    // the window is open now, so we may speak first
    Facebook::askQuestion(Q::app(), $params['senderId'],
        "Glad you're here. Which of these are you interested in?", array(
            'Sunday dinner' => 'EV_SUNDAY',
            'Hebrew classes' => 'EV_HEBREW'
        ));
}
```

```php
// handlers/YourApp/after/Facebook_webhook_comments.php — the caption route
function YourApp_after_Facebook_webhook_comments($params)
{
    $value = $params['value'];
    if (stripos(Q::ifset($value, 'message', ''), 'SUNDAY') === false) {
        return;
    }
    $auth = Facebook::authenticateLink(array('page' => 'hebrewsapp'));
    Facebook::privateReplyToComment(Q::app(), $value['comment_id'],
        "Here are the details — tap to see them and save your spot: " . $auth['url']);
}
```

Both paths end in the same place: a thread, an open window, and a token that identifies the person on your side.

## Method surface

```php
// Page tags → the same wall the Instagram plugin renders
Facebook::getPageTagged($appId, $options);
Facebook::syncPageTagged($appId, $publisherId, $streamName);

// comments
Facebook::getComments($appId, $postId, $options);
Facebook::replyToComment($appId, $commentId, $text);
Facebook::commentOnPost($appId, $postId, $text);
Facebook::hideComment($appId, $commentId, true);
Facebook::deleteComment($appId, $commentId);
Facebook::privateReplyToComment($appId, $commentId, $text);

// lead ads
Facebook::getLead($appId, $leadgenId);
Facebook::flattenLead($lead);
Facebook::getLeadForms($appId);
Facebook::getFormLeads($appId, $formId, $options);

// messaging
Facebook::sendMessage($appId, $psid, $text, $options);
Facebook::askQuestion($appId, $psid, $text, $answers);
Facebook::getConversation($appId, $psid);

// webhooks
Facebook::subscribePageWebhooks($appId, $fields);
Facebook::verifyWebhookSignature($rawBody);
Facebook::respondToWebhookChallenge();

// auth onramps
Facebook::deepLink($page, $ref);               // m.me/{page}?ref=
Facebook::authenticateLink($options);          // provisions an intent, returns the link
Facebook::handleRef($ref);                     // intent | invite | campaign
Facebook::userProfile($appId, $psid);
Facebook::importProfile($appId, $psid, $fieldNames);
Facebook::userIcon($appId, $psid, $sizes);
Facebook::reserveIdentity($appId, $xid, $extras);

// welcome screen — prerequisite for referrals into cold threads
Facebook::setGetStarted($appId, $payload);
Facebook::setGreeting($appId, $text);
Facebook::setIceBreakers($appId, $questions, $options);   // platform: instagram|messenger
Facebook::setPersistentMenu($appId, $items, $options);
Facebook::getMessengerProfile($appId, $fields, $options);
Facebook::deleteMessengerProfile($appId, $fields, $options);
```

Client side, in `web/js/Facebook.js`:

```javascript
Q.Links.messengerDM(page, ref);        // m.me
Q.Links.instagramDM(username, ref);    // ig.me — shared helper, both platforms
Q.Facebook.authenticate({page: 'hebrewsapp', onSuccess: ...});
Q.Facebook.showCodeDialog(ref, url);   // desktop and no-referral fallback
```

Every Page-side call routes through `pageRequest()`, which uses the **Page** token rather than the user token. Both hang off the same `Users_ExternalFrom` record and using the wrong one fails in confusing ways.

## Events

All pure, so an app hooks them without shipping a main handler file.

`Facebook/webhook/` + `message`, `referral` (carries `adId` and `ref`), `postback`, `threadControl`, `leadgen`, `mention`, `feed`.

These are renames of the `Instagram/webhook/*` equivalents and are breaking for anyone who hooked them — see MOVES.md.

## Permissions

| Capability | Needs |
|---|---|
| Page tags | `pages_read_user_content` |
| Comments | `pages_read_engagement`, `pages_manage_engagement` |
| Messaging | `pages_messaging` |
| Lead ads | `ads_management`, `leads_retrieval`, `pages_manage_ads`, `pages_show_list`, `pages_read_engagement` |
| Webhook subscribe | `pages_manage_metadata` |

**Correction worth reading before planning around this.** Standard Access is about whose accounts you may operate on, not which humans may interact with you — and everyone who messages your Page is a third party even when the Page is yours. At Standard Access, or in Development Mode, the app works **only for people with a role on it**. So the read surface (Page tags, comments by polling, publishing) needs no review, while the **messaging** surface — bots, referral authentication, private replies, handover — does. Onboarding.md has the full breakdown.
