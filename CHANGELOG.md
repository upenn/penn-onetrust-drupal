# Changelog

The Drupal module and the WordPress plugin share version numbers. Releases are git tags on this repository.

## 1.2.1

First tagged release. Before this, the module was installed from `dev-main`. The version number matches the WordPress plugin's.

- **Changed:** the module no longer injects `OtAutoBlock.js`. Penn does not use OneTrust's script auto-blocking, so only `otSDKStub.js` and the optional `OptanonWrapper` are added, in module mode and in the manual snippet.
- **Changed:** the head-order check (site log and audit report) now requires `otSDKStub.js` to be the first script in `<head>`. It previously checked for `OtAutoBlock.js`.
- **Upgrading:** if you use manual injection, delete the `OtAutoBlock.js` script line from your theme's `html.html.twig`. Updating the module does not change your theme.
