# Licenser Client SDK — AI Agent Development & Review Standards

This repository owns the **Licenser Client SDK** (`LicenserWP/client`), a lightweight, embeddable WordPress plugin/theme client library (`src/` + `assets/`). Because this library is bundled inside third-party commercial WordPress plugins and themes, **it must meet strict WordPress.org Plugin Review security, coding, and compatibility standards.**

> **Git Rule:** This is an independent Git repository (often checked out as a nested submodule inside host plugins such as `licenser-pro/licenser`). Always verify `git rev-parse --show-toplevel`, branch, and status directly inside this directory. Never commit or push without explicit authorization.

---

## 1. Official WordPress.org References

- **Detailed Plugin Guidelines (Rules 1–18):** https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/
- **Plugin Security Handbook:** https://developer.wordpress.org/plugins/security/
- **Nonces:** https://developer.wordpress.org/apis/security/nonces/
- **When to Use Nonces:** https://developer.wordpress.org/news/2023/08/understand-and-use-wordpress-nonces-properly/#when-to-use-nonces
- **Escaping Data:** https://developer.wordpress.org/apis/security/escaping/
- **Sanitizing Data:** https://developer.wordpress.org/apis/security/sanitizing/
- **Determining Plugin & Content Directories:** https://developer.wordpress.org/plugins/plugin-basics/determining-plugin-and-content-directories/
- **Plugin Check (PCP):** https://wordpress.org/plugins/plugin-check/

---

## 2. Mandatory SDK Review Checklist

### 2.1 Nonces & User Permissions Before Processing Requests
- Every AJAX handler, admin form submit, and settings/insights action MUST verify **both** `current_user_can( 'manage_options' )` and an explicit `wp_verify_nonce()` (plus `POST` method enforcement) **before** reading saved license keys, modifying options, or firing remote requests.
- Never rely on `is_admin()` alone as a capability check.
- Never render saved license keys in HTML inputs/forms or return saved keys in AJAX JSON responses.

### 2.2 Input Sanitization & Late Escaping (PHP & JS)
- Always `wp_unslash()` and sanitize all `$_GET`, `$_POST`, `$_REQUEST`, and `$_SERVER` inputs before use.
- Escape every rendered value in `src/views/*.php` using `esc_html()`, `esc_attr()`, `esc_url()`, or `wp_kses_post()`.
- In `assets/js/admin.js`, always use `textContent` for untrusted/error messages; never pass raw remote server responses to `innerHTML`, and if building HTML attributes in JS, escape `&`, `<`, `>`, `"`, and `'` explicitly.
- Keep zero inline `<script>` or `<style>` tags in PHP view templates; enqueue external assets via `wp_enqueue_script()` / `wp_enqueue_style()` strictly on the SDK's own/configured host screens.

### 2.3 Determining Files, Directories & URLs Correctly
- Use `plugin_dir_path()`, `plugin_dir_url()`, `plugins_url()`, `get_theme_file_uri()` / `wp_normalize_path()`, and `wp_upload_dir()` for local file/asset resolution — never hardcode `/wp-content` or `/wp-content/plugins`.
- Never hardcode local `/wp-json/` endpoints; use `rest_url()` for local WordPress REST routes. *(Note: the remote license server endpoint built from `$this->api_url` targets an external server and must remain filterable via `licenser_endpoint` so custom REST prefixes on the server remain supported.)*
- Include `if ( ! defined( 'ABSPATH' ) ) { exit; }` at the top of every PHP file in `src/` and `src/views/`.

### 2.4 Network, Privacy, Tracking & Isolation Standards
- **Opt-in telemetry only (Guideline #7):** `Insights` must remain strictly opt-in (`insights => false` by default) with explicit user consent and transparent opt-out.
- **Secure HTTP requests:** Always enforce TLS verification (`sslverify => true`), `redirection => 0`, bounded response sizes, and HTTPS enforcement outside local dev hosts (explicitly overridable only via `licenser_allow_insecure_http`).
- **Namespace & cache isolation:** Keep all classes in the versioned namespace (`Licenser\Sdk\V2_0_1`) with guarded legacy aliases only; bind update/version transients to server URL, product UUID, version, and saved credentials so sibling plugins never collide.
- **No global hook/upload side effects:** Never mutate global options or attach unremoved global filters affecting unrelated host plugins.
- **Human-readable & GPLv2+ compatible:** Keep all PHP, JS, and CSS unminified/readable with no external CDNs and no obfuscated code.

---

## 3. Verification Commands

Run from the SDK root (or parent host plugin such as `licenser-pro/`):

```sh
# 1. PHP syntax lint
find src -name '*.php' -exec php -l {} \;

# 2. Direct-access ABSPATH guard & zero inline <script>/<style> tags
find src -name '*.php' -print0 | while IFS= read -r -d '' f; do
  grep -q "ABSPATH" "$f" || echo "MISSING ABSPATH: $f"
done
grep -rnE '<(script|style)\b' src/

# 3. Static pattern scan (hardcoded /wp-content, dangerous calls)
grep -rnE "wp-content|upload_dir|readfile|eval\(|exec\(|shell_exec|unserialize\(" src/ assets/

# 4. JS syntax check
find assets -name '*.js' -exec node --check {} \;

# 5. WPCS / PHPCS & SDK unit tests (when checked out under licenser-pro/licenser)
"$HOME/.config/composer/vendor/bin/phpcs" --standard=../phpcs.xml .
python3 -B ../tests/test_sdk.py
python3 -B ../tests/test_sdk_ajax.py
```
