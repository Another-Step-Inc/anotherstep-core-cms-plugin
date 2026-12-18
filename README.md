# WordPress Core CMS Plugin

The plugin remains responsible for WordPress content types, editor integrations, REST/GraphQL APIs, and staged content plus approval-state storage. Admin Portal is the only supported review UI for content approvals and owns the development change-request workflow.

## Admin Portal integration

Set `WORDPRESS_PORTAL_SHARED_SECRET` in the WordPress container and in the Admin Portal environment to the same random value of at least 32 characters. Keep it secret and use HTTPS outside local development. The plugin accepts an Application Password-authenticated request to:

- `GET /wp-json/anotherstep/v1/portal/identity` returns the authenticated WordPress user's ID, email, display name, roles, and the content capabilities used by the Portal.

Portal service requests use signed `X-AS-Portal-*` headers. The signature covers the acting WordPress user ID, timestamp, nonce, HTTP method, REST route, and raw request body. WordPress validates the signature, sets the current user to that actor, and checks their current capabilities before returning staged content or making a decision.

## WordPress content editing and Portal approval

Edit and save content in WordPress. Supported types are posts, pages, Services, Values, and Promos. Edits to published content remain staged while the live version stays unchanged. New drafts are staged on their first save. Native WordPress edit locks remain active; the plugin no longer clears them or lets reviewers bypass them.

The WordPress approval metabox, dashboard widget, and direct merge action are not active. The WordPress editor cannot directly publish supported content types. The Portal is the only supported place to review the staged diff and approve, reject, or request changes. Approval checks that the acting user can edit and publish that post type (or has `approve_content_merge`) and prevents self-approval.

- `GET /wp-json/anotherstep/v1/staging/pending` returns staged submissions the acting user is permitted to publish, excluding that user's own submissions.
- `POST /wp-json/anotherstep/v1/staging/{post_id}/decision` accepts `{"decision":"approve"}`, `{"decision":"reject","note":"..."}`, or `{"decision":"request_changes","note":"..."}`. Requesting changes requires a note. Approval merges the staged version and publishes it; rejection discards the staged version.

The former `/staging/{post_id}/submit` endpoint is removed. Saving from the WordPress editor stages the content automatically; the Portal no longer accepts content text for submission.

## Development workflow retirement

The WordPress dev-task approval gate, metaboxes, dashboard widget, and deployment webhook are no longer initialized. Existing `dev_task` posts remain registered as a hidden archive and are not deleted. New development change requests and their four-stage approvals belong in Admin Portal.
