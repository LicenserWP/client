# Licenser Client for WordPress plugins and themes

Copy the complete `licenser/` directory, including `src/` and `assets/`, into the
product. Each class has one implementation in `src/` under namespace
`Licenser\Sdk\V2_0_1`. Source-only `composer.json` maps that PSR-4 prefix directly
to `src/`; Composer is optional and no generated vendor directory is needed.
Pin this SDK revision with your release. Future SDK versions
must use their own version namespace so another product cannot load a different
implementation into the same class names. Wire parameter `client` stays `2.0.1`.

New integrations need one cached factory function, called from the main plugin
file (or theme's `functions.php`) during file loading. `Client::init()` registers
activation/deactivation or theme-switch callbacks immediately, enables each
selected service once, and defers license-page configuration until `init`.
Do not wrap the factory call in another `init` or `plugins_loaded` callback.
SDK Studio in Licenser Free generates the complete one-function setup.

```php
function my_product_licenser_client() {
    static $client = null;
    if ( null === $client ) {
        if ( ! class_exists( 'Licenser\\Sdk\\V2_0_1\\Client', false ) ) {
            require_once __DIR__ . '/licenser/src/Client.php';
        }
        $client = new \Licenser\Sdk\V2_0_1\Client(
            'YOUR-PRODUCT-UUID', 'My Product', __FILE__, 'https://your-license-server.example'
        );
        $client->init(
            [
                'license'  => [
                    'type'    => 'section',
                    'screens' => [ 'settings_page_my-product' ],
                ],
                'updater'  => true,
                'insights' => false,
            ]
        );
    }
    return $client;
}
my_product_licenser_client();
```

For a standalone page, use `license => ['type' => 'options']` (or the existing
`menu` / `submenu` settings). `license => false` hides the UI while allowing the
updater to manage its own license service. `updater` defaults to true and
`insights` defaults to false. Repeated `init()` calls return the same client;
the first configuration wins. Existing lower-level service APIs remain supported:
`license()`, `add_settings_page()`, `updater()` and legacy `updater()->init($client)`.

## Embed the form in an existing admin screen

Configure `type => section` and the exact host `screens` as above. These are the
screen IDs from `get_current_screen()->id`, normally the hook suffix returned by
`add_menu_page()` / `add_submenu_page()`. Multiple screen IDs can be listed.
The SDK enqueues assets before the admin page head on those screens, without
adding a menu or changing the host page canvas. It remains styled without Free.

Place **one** of these at the desired location in the admin template:

```php
my_product_licenser_client()->license()->license_fields();
// Or the existing product-specific action:
do_action( 'licenser_activation_fields-YOUR-PRODUCT-UUID' );
```

Render outside an existing `<form>`: the SDK owns its own form and POST handler.
The direct method and action both enforce `manage_options`; this is an admin UI,
not a frontend shortcode. Form IDs are unique if a template renders it more than
once. Existing host enqueue callbacks can still call `$client->enqueue_assets()`.
No filter is required to place the form.

The four class files also preserve `Licenser\Client`, `License`, `Updater` and
`Insights` as guarded aliases when compatible legacy names are available. There
are no separate compatibility wrappers or duplicate implementations. New
integrations require `src/Client.php` and instantiate the versioned class; this
works even when an older SDK has already claimed `Licenser\Client`. Services use
the same namespace internally, and each client owns its own updater instance.

```text
licenser/
├── assets/
│   ├── css/admin.css
│   └── js/admin.js
└── src/
    ├── Client.php
    ├── License.php
    ├── Updater.php
    ├── Insights.php
    └── views/
        ├── license.php
        └── feedback.php
```

The earlier unpublished `src/Sdk/V2_0_1/` paths have been consolidated into `src/`.
Regenerate any setup snippet copied from that intermediate layout. The original
SDK `src/*.php` entry paths, legacy class names and public APIs remain supported.

Existing option names (`licenser_{md5(slug)}_manage_license` and the version-info
transient), AJAX actions, cron names, public routes, and lifetime/unlimited values
remain supported. Transient contents are private: old cached responses are safely
refetched and new cache entries bind server, UUID, version and saved credentials.
The configured UUID defines the remote product; local and catalog slugs may differ.

Licensing requests use TLS verification, no redirects and bounded responses. HTTPS
is required outside localhost, loopback IPs, `.local`, `.localhost`, and `.test`.
Trusted embedding code can override `licenser_allow_insecure_http` explicitly.
The existing `licenser_endpoint` filter remains supported and receives the client
as an optional second argument. Do not override it globally to route unrelated
products to one server.

Saved keys are never rendered in forms or returned by administrative AJAX.
Administrator capability and nonce checks are independent. Failed deactivation
keeps the key; transient HTTP/schema errors preserve last confirmed entitlement.
Valid server rejections remain authoritative. Successful license changes invalidate
credential-bearing update metadata without clearing unrelated products.

All UI assets are external and scoped to the SDK, with file-based cache versions.
Standalone screens follow Licenser’s topbar/card/control design; embedded cards
inherit matching `--lic-*` design tokens with standalone defaults.
Strings use the embedding product's text domain. Include literal `__trans()` and
`_etrans()` calls in the host catalog extractor; Pro's `scripts/make_pot.py` does so.

Insights remains optional and is never enabled by licensing/updating. It requires
explicit administrator consent even when a send is forced. It sends only the
disclosed site URL and limited environment/version counts to the configured
self-hosted server. It collects no names, email, IP, site titles or plugin names,
does not transmit arbitrary `add_extra()` data, and makes no third-party IP lookup.
Opting out sends nothing. Feedback is explicit, skippable and nonce/capability/
consent protected. No HTTP call runs as a deactivation side effect.

This project originated as a fork of [Appsero Client](https://github.com/Appsero/client).
