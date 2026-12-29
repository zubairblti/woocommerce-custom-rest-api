# MGOIS WooCommerce Custom REST API

Read-only native WordPress REST API for retrieving WordPress users, WooCommerce orders, guest orders, saved payment methods, and selected customer metadata. Clients can consume it from Laravel, another WordPress site, Node.js, or any server-side application that supports HTTPS requests.

## Repository details

**Suggested repository name:** `mgois-woocommerce-custom-rest-api`

**GitHub description:** Read-only native WordPress REST API for WooCommerce users, orders, guest orders, saved payment methods, and customer metadata with SHA-256 API-key authentication.

## Important security fix before publishing

The supplied `custom-rest-api.php` currently contains this field in `user_data()`:

```php
'password' => $user->user_pass,
```

**Remove that line before deploying or publishing.** It exposes WordPress password hashes in API responses. Do not expose password hashes through this API.

## 1. Install and load the PHP file

Place `custom-rest-api.php` in the active child theme, for example:

`wp-content/themes/your-child-theme/custom-rest-api.php`

Load it from the active theme's `functions.php`:

```php
require_once get_stylesheet_directory() . '/custom-rest-api.php';
```

If it is inside a subfolder, update the path accordingly:

```php
require_once get_stylesheet_directory() . '/inc/custom-rest-api.php';
```

This is backend PHP, **not a JavaScript or CSS asset**. Do not use `wp_enqueue_script()` or `wp_enqueue_style()` for it. For a long-term production integration, consider loading it as a custom plugin or must-use plugin so it remains active if the theme changes.

The file registers routes on `rest_api_init`. The API base URL is:

`https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1`

## 2. Generate and configure the API key

The current code supports one shared raw API key and its SHA-256 hash.

### Generate a raw key

Run on a trusted machine with PHP CLI:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Save the resulting 64-character raw key privately.

### Generate its SHA-256 hash

Replace `PASTE_RAW_KEY_HERE` with the raw key:

```bash
php -r "echo hash('sha256', 'PASTE_RAW_KEY_HERE'), PHP_EOL;"
```

### Put the hash in the SOURCE site's `wp-config.php`

Add this above the “That's all, stop editing” comment:

```php
define( 'CUSTOM_REST_API_KEY_HASH', 'PASTE_SHA256_HASH_HERE' );
```

**The hash goes in the source site's `wp-config.php`. Do not put the raw key there.**

### Send the raw key from the consuming server

Every request must include:

```http
X-API-Key: YOUR_RAW_API_KEY
Accept: application/json
```

The client sends the raw key; the source API hashes it with SHA-256 and compares it to `CUSTOM_REST_API_KEY_HASH` using `hash_equals()`.

| Value | Store/use it here | Purpose |
|---|---|---|
| Raw API key | Secret environment/config on the server making requests | Sent in `X-API-Key` |
| SHA-256 hash | Source site's `wp-config.php` as `CUSTOM_REST_API_KEY_HASH` | Server-side verification |

Never expose the raw key in browser JavaScript, public HTML, a public mobile app bundle, screenshots, logs, or GitHub. Do not commit either key or hash.

**Current limitation:** the PHP code uses one configured key, not separate keys or per-client permissions for Laravel, WordPress, and Node.js. Implement per-client credentials and revocation if independent client access is required.

## 3. Complete endpoint list

All endpoints use `GET` and require the `X-API-Key` header.

| Method | Endpoint | Purpose |
|---|---|---|
| GET | `/users` | Retrieve all WordPress users |
| GET | `/users/{id}` | Retrieve one user |
| GET | `/users/{id}/meta` | Retrieve selected allowed metadata for one user |
| GET | `/users/{id}/payment-methods` | Retrieve one user's saved WooCommerce payment tokens |
| GET | `/payment-methods` | Retrieve saved payment tokens across registered users |
| GET | `/users/{id}/orders` | Retrieve one registered customer's orders |
| GET | `/users/{id}/orders/{order_id}` | Retrieve one order only if it belongs to that user |
| GET | `/orders` | Retrieve registered-customer orders |
| GET | `/orders?guest=true` | Retrieve guest checkout orders |
| GET | `/orders/{order_id}?guest=true` | Retrieve one order only if it is a guest order |

### Users — `GET /users`

Returns user ID, username, first/last name, display name, email, nickname, registration date, roles, website, description, phone, billing address, and shipping address.

Supported query parameters:
- `search` — search users
- `role` — filter by WordPress role
- `sort` — `ID`, `user_login`, `display_name`, or `user_registered`
- `order` — `ASC` or `DESC` (default `DESC`)

Example:

`GET /users?role=customer&sort=ID&order=ASC`

The current code requests all matching users (`number = -1`); pagination is not implemented.

### One user — `GET /users/{id}`

Example: `GET /users/1049`

Returns the same user profile structure for one user.

### Selected user metadata — `GET /users/{id}/meta`

Example: `GET /users/1049/meta`

Returns only the keys listed in `user_meta_keys()` in the PHP file (selected billing/shipping fields). It does not return every arbitrary user-meta field.

### One user's saved payment methods — `GET /users/{id}/payment-methods`

Example: `GET /users/1049/payment-methods`

Returns available WooCommerce token fields such as token ID, gateway, type, brand, last four digits, expiry month/year, default-card flag, and Stripe customer/payment-method/source identifiers where available.

This is saved-token information, not a complete payment history. Full card numbers and CVC/CVV are not returned.

### All saved payment methods — `GET /payment-methods`

Returns saved payment-token records across registered users. Each record includes `user_id` to associate it with the corresponding destination user. `total` counts payment-method records, not unique users.

### One customer's orders — `GET /users/{id}/orders`

Example: `GET /users/1049/orders`

Supported query parameters:
- `status` — comma-separated WooCommerce statuses, e.g. `processing,completed`
- `sort` — `date`, `id`, or `total`

Example: `GET /users/1049/orders?status=processing,completed&sort=date`

### One specific customer's order — `GET /users/{id}/orders/{order_id}`

Example: `GET /users/1049/orders/5001`

The endpoint returns the order only if its customer ID matches the supplied user ID.

### Registered-customer orders — `GET /orders`

Example: `GET /orders`

Optional `status` and `sort` parameters work as described above. The current implementation discovers registered customer IDs using legacy `wp_posts` and `wp_postmeta` tables, then queries each customer. Verify compatibility with the store's WooCommerce order storage configuration, especially HPOS, before production use.

### Guest orders — `GET /orders?guest=true`

Example: `GET /orders?guest=true`

Returns orders whose WooCommerce customer ID is `0`. The `guest=true` parameter is required.

### One guest order — `GET /orders/{order_id}?guest=true`

Example: `GET /orders/5002?guest=true`

Returns the requested order only if it is a guest order. The `guest=true` parameter is required.

## 4. Order data

Order responses include available fields such as order ID, customer ID, status, creation date, currency, total, subtotal, payment method, billing/shipping addresses, and line items (item ID, name, quantity, line total). The code may also return the explicitly selected `approved_gateway_reference` order metadata when present.

Gateway references and Stripe IDs are not full card details and do not guarantee that a payment method can be reused on another store.

## 5. cURL examples

### All users

```bash
curl -X GET "https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1/users" \
  -H "X-API-Key: YOUR_RAW_API_KEY" \
  -H "Accept: application/json"
```

### Registered orders

```bash
curl -X GET "https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1/orders" \
  -H "X-API-Key: YOUR_RAW_API_KEY" \
  -H "Accept: application/json"
```

### Guest orders

```bash
curl -X GET "https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1/orders?guest=true" \
  -H "X-API-Key: YOUR_RAW_API_KEY" \
  -H "Accept: application/json"
```

### All saved payment methods

```bash
curl -X GET "https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1/payment-methods" \
  -H "X-API-Key: YOUR_RAW_API_KEY" \
  -H "Accept: application/json"
```

## 6. Use from Laravel

Keep the raw key in the destination Laravel app's server-side `.env`:

```env
MGOIS_API_BASE_URL=https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1
MGOIS_API_KEY=YOUR_RAW_API_KEY
```

In `config/services.php`:

```php
'mgois' => [
    'base_url' => env('MGOIS_API_BASE_URL'),
    'key' => env('MGOIS_API_KEY'),
],
```

Example backend request:

```php
use Illuminate\Support\Facades\Http;

$response = Http::withHeaders([
    'X-API-Key' => config('services.mgois.key'),
    'Accept' => 'application/json',
])->get(rtrim(config('services.mgois.base_url'), '/') . '/users');

if ($response->successful()) {
    $users = $response->json('data');
} else {
    // Handle/log the HTTP error safely.
}
```

Do not call the source API directly from browser JavaScript. After `.env` changes, clear/rebuild Laravel config cache as appropriate.

## 7. Use from another WordPress site

Keep the raw key in the destination site's server-side configuration (for example, a constant in `wp-config.php` or an environment variable), not in frontend JavaScript.

```php
$response = wp_remote_get(
    'https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1/users',
    array(
        'timeout' => 30,
        'headers' => array(
            'X-API-Key' => 'YOUR_RAW_API_KEY',
            'Accept'    => 'application/json',
        ),
    )
);

if ( ! is_wp_error( $response ) ) {
    $status = wp_remote_retrieve_response_code( $response );
    $body   = json_decode( wp_remote_retrieve_body( $response ), true );

    if ( 200 === $status && is_array( $body ) ) {
        $users = $body['data'] ?? array();
    }
}
```

For production, read the key from a constant/environment variable instead of hardcoding it in a committed file.

## 8. Use from Node.js

Keep credentials in the Node.js server environment:

```env
MGOIS_API_BASE_URL=https://YOUR-SOURCE-DOMAIN.com/wp-json/custom/v1
MGOIS_API_KEY=YOUR_RAW_API_KEY
```

Example using built-in `fetch`:

```js
const response = await fetch(
  `${process.env.MGOIS_API_BASE_URL}/users`,
  {
    method: "GET",
    headers: {
      "X-API-Key": process.env.MGOIS_API_KEY,
      "Accept": "application/json"
    }
  }
);

if (!response.ok) {
  throw new Error(`MGOIS API request failed: ${response.status}`);
}

const result = await response.json();
const users = result.data;
```

Never bundle the raw key into browser-side code.

## 9. Recommended migration order and benefits

For a source-to-destination WooCommerce migration:

1. **Users — `/users`:** create/match destination users first and save a source-user-ID to destination-user-ID mapping.
2. **Registered orders — `/orders`:** import registered-customer orders and map each source `customer_id` to the destination user ID.
3. **Payment methods — `/payment-methods`:** use each record's `user_id` to associate tokens with the mapped destination user. Verify gateway-specific token-storage requirements.
4. **Guest orders — `/orders?guest=true`:** import guest orders without assigning them to registered users unless you have a deliberate, verified matching rule.

Benefits:
- Centralized, read-only access to source-store data.
- Can be consumed by different backend technologies.
- Separate endpoints let an importer retrieve only the data it needs.
- User/order IDs support mapping between source and destination stores.
- User-specific order routes check that the requested order belongs to the requested customer.
- Guest orders are handled separately from registered-customer orders.
- Saved payment-token metadata can support a carefully validated migration workflow.

Build imports to be repeatable/idempotent and prevent duplicate users, orders, and payment tokens. Store source IDs as migration references.

## 10. Responses, errors, and limits

Successful list responses generally contain `success`, `total`, and `data`, or an endpoint-specific key such as `payment_methods`.

| HTTP status | Meaning |
|---|---|
| `200` | Request succeeded |
| `400` | Invalid ID, missing guest filter, or HTTPS requirement not met |
| `401` | Missing or invalid API key |
| `404` | User or order not found |
| `429` | Rate limit exceeded |
| `500` | Server-side configuration error |
| `503` | WooCommerce unavailable for an endpoint that requires it |

The current code applies a basic limit of 120 requests per minute per client IP and writes rate-limit/audit files under PHP's system temporary directory. Confirm that the directory is writable and appropriate for the hosting environment.

## 11. Current implementation limitations and deployment checklist

- [ ] Remove `'password' => $user->user_pass` from `user_data()` before deployment/publication.
- [ ] Verify no password hash or other credential appears in any endpoint response.
- [ ] Use HTTPS on staging and production.
- [ ] Store raw keys only on trusted backend systems; store the SHA-256 hash in the source site's `wp-config.php`.
- [ ] Never commit keys, hashes, database credentials, or production secrets to GitHub.
- [ ] Test on staging before production.
- [ ] Verify HPOS compatibility for the bulk registered-orders query, which currently uses legacy `wp_posts`/`wp_postmeta` tables to discover registered customer IDs.
- [ ] Review whether billing/shipping data and payment-token identifiers are necessary for each integration.
- [ ] Confirm Stripe account and live/test-mode compatibility before attempting token migration. A `cus_...` or `pm_...` ID alone does not guarantee a reusable destination payment method.
- [ ] Do not import WordPress password hashes as destination user passwords.
- [ ] Plan pagination/batching before using this on a large store: current bulk endpoints return all matching records in one response.
- [ ] Consider per-client keys, key rotation/revocation, and per-client permissions if multiple independent applications consume the API.

Additional code-specific notes:
- Current authentication is one shared API key/hash, not multiple client credentials or field-level client permissions.
- The API is read-only and registers GET routes.
- `/orders?guest=true` is the guest-order listing route. There is no separate `/guest-orders` route registered.
- A `guest_orders()` method exists in the PHP class but is not registered in the route list.
- The user metadata endpoint returns a fixed allowlist, not every user-meta field.
- The current bulk user/order/payment-method retrieval is not paginated.

## 12. License

Choose and add an appropriate open-source license before publishing. This project should not imply official affiliation with WordPress, WooCommerce, Stripe, or gateway providers.
