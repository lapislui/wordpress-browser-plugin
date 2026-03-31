# Client Review System

Monorepo scaffold for a three-part review workflow:

- `react-server`: API server for authentication, change requests, decisions, and chat.
- `wordpress-plugin`: WordPress plugin that shows client review items inside `wp-admin`.
- `browser-extension`: Browser extension that lets clients approve, decline, or comment on changes while viewing a site.

## Workflow

1. A WordPress site installs the plugin and points it at the React server.
2. The browser extension logs a client into the React server.
3. The extension reads change requests for the current page and lets the client approve, decline, or chat.
4. The React server stores those actions.
5. The WordPress plugin pulls those stored items into `wp-admin` and links directly to the edited post screen.

## Repo Layout

- `react-server`
- `wordpress-plugin/client-review-bridge`
- `browser-extension`

## Current Status

This repo is a working scaffold, not a production-ready release. It includes:

- REST API contract and local JSON persistence
- Vercel KV fallback support through `KV_REST_API_URL` and `KV_REST_API_TOKEN`
- token-based login flow
- a React dashboard for creating site credentials and client logins
- browser extension popup + floating review panel
- WordPress admin page with deep links to `post.php`

## Next Steps

1. Run `npm install`.
2. Start the local server with `npm run dev`.
3. Open `http://localhost:4010` and create a site + client login from the React dashboard.
4. In WordPress, install the plugin from `wordpress-plugin/client-review-bridge`.
5. Paste the returned WordPress API key into the plugin settings or create it from the plugin review page.
6. Load `browser-extension` in Chrome/Edge developer mode and log in with the client email/password.
7. Deploy `react-server` to Vercel. For persistent storage there, add Vercel KV env vars: `KV_REST_API_URL` and `KV_REST_API_TOKEN`.
