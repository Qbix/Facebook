# Patches

Unified diffs, **not applied**. Generated against the tree as it stands.

```sh
cd platform/plugins
git apply --check Facebook/patches/users.patch       # dry run first
git apply Facebook/patches/users.patch
git apply Facebook/patches/instagram.patch
```

`users.patch` covers Phase 2 of MOVES.md — the couplings inside core Users:

- deletes the unconditional `include_once` of the Facebook polyfills
- replaces the `case 'facebook'/'twitter'` arm in `hashing()` with a
  `Users/identifierType` before-event hooked from the existing `default:` arm
  (the switch already had a default, so a second one would be a parse error)
- replaces the hard-coded `fb:app_id` meta with a `Users/metas` event
- moves the Safari auth-payload block out of `Users/before/Q_objects`
- makes `login.using` config-driven instead of `"native,web3,facebook"`

`instagram.patch` covers Phase 3:

- the webhook stops accepting `object: page`; those go to `Facebook/webhook`
- the leadgen branch is removed
- `requires` gains `Facebook: 0.1`

Not in the patches, because they are moves rather than edits — see MOVES.md for
the `git mv` list — and one deletion: `Instagram/classes/Facebook.php`, which
this plugin supersedes.

## Verify before you trust these

Neither patch has been applied or run. The Users edits touch code paths every
plugin uses, so at minimum:

1. `git apply --check` both.
2. Run the Instagram plugin's own suites — `php tests/run.php` and
   `QBIX_APP_DIR=... php tests/integration.php`.
3. Exercise a native login and a Facebook login, since `hashing()` is on the
   identity path and `login.using` changes what the client offers.

## Verified

Both patches pass `git apply --check --directory=platform/plugins` against a
Platform checkout with the Instagram plugin installed. That proves they apply,
not that they work — the Users edits touch `hashing()`, which is on the identity
path, so exercise a native login and a Facebook login after applying.

The handlers that receive what `users.patch` removes ship in this plugin:
`Facebook/before/Users_identifierType`, `Facebook/before/Users_metas`, and
`Facebook/before/Q_objects` (polyfills + Safari auth payload). Apply the patch
and install this plugin in the same deploy, or Facebook login degrades quietly.

## Q.Links extensions

No more paste-in fragments. The seven link methods now live on the Facebook class as static methods and are registered via `Q/Links` config in `plugin.json`, so `Q_Links::__callStatic` dispatches them automatically when application code calls `Q_Links::messengerDM(...)`, `Q_Links::instagram(...)`, etc.

On the JS side, `Facebook.js` extends `Q.Links` directly when the plugin loads.

Both sides produce byte-identical URLs for the same inputs (matters for QR codes).

**Prerequisite**: `Q_Links::__callStatic` has a bug — `call_user_func` is dead code after a `throw`. Apply `q-links.patch` to fix it, or the config-registered methods will silently return null. See `q-links.patch` in this directory.
