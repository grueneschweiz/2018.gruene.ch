# Must-use plugins shipped with the theme

Files in this folder are **not** loaded by the theme. They have to run before
plugins load, which only a must-use plugin in `wp-content/mu-plugins/` can do.
They ship with the theme so they stay in sync with the theme code they depend on.

## Lean form endpoints

[`lean-form-endpoints.php`](lean-form-endpoints.php) loads only the plugins the
form endpoints need:

| Request | Plugins kept |
| --- | --- |
| `GET /wp-json/supt-form/v1/nonce` | ACF Pro |
| `GET /wp-json/supt-form/v1/progress/{id}` | ACF Pro, Polylang Pro |
| `POST /wp-admin/admin-ajax.php` with `action=supt_form_submit` | ACF Pro, Polylang Pro, Theme Translation for Polylang |

All other requests are not affected. Measured on staging (2026-11-24): nonce
740 → 135 ms CPU, submit about 750 → 230 ms CPU.

ACF Pro is required in every case, because the theme only loads its form
module if ACF Pro is active. **When the form code starts to depend on another
plugin, add it to `KEEP`.**

Responses carry an `X-SUPT-Lean: <endpoint>` header, to check it is active.

### Enable on a site

Copy the loader into the site's must-use plugins:

```bash
cp wp-content/themes/les-verts/mu-plugins/loader.php \
   wp-content/mu-plugins/les-verts-lean-form-endpoints.php
```

The loader does nothing if the theme file is missing, and the logic does
nothing unless `les-verts` is the active theme. Only unprefixed `/wp-json/`
URLs are matched (not language-prefixed ones like `/fr/wp-json/`).

### Disable

Remove the loader, or set `define( 'SUPT_LEAN_FORM_ENDPOINTS', false );` in
`wp-config.php`.
