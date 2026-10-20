# WordPress Core CMS Plugin

## 🧞 Commands

All commands are run where the `package.js` files are. Must run commands in a docker container.

There are two methods to run this project:

### Method 1: Run Docker in Powershell

```
docker run --rm -v "${PWD}:/app" -w /app node:20-alpine npm run build
```

```
docker run --rm -v "${PWD}:/app" -w /app node:20-alpine npm start
```

### Method 2: Run Docker Compose and Run in Docker Container

Start the containers.

```
docker compose up -d
```

Exec into the container just started. The name builder comes from the `docker-compose` file

```
docker compose exec builder sh
```

Once in the container, and have changes to the blocks directory, from /app/blocks which is the working directory.

```
npm run build
```

## Astro content approval API

The Astro Admin Portal can use the authenticated WordPress REST API to review staged content without opening Gutenberg. Approval routes require a WordPress user with the `approve_content_merge` capability; submitters must have permission to edit the post.

- `GET /wp-json/anotherstep/v1/staging/pending` returns pending submissions with the staged title, author, submission time, and the previous/submitted title and content in `diff`.
- `POST /wp-json/anotherstep/v1/staging/{post_id}/submit` submits a staged version. Optional `title` and `content` fields replace the staged values; omitted fields use the existing staged version or the current post content. Unpublished posts become WordPress `pending`; already-published posts stay live while their staged version awaits approval.
- `POST /wp-json/anotherstep/v1/staging/{post_id}/decision` accepts `{"decision":"approve"}`, `{"decision":"reject","note":"..."}`, or `{"decision":"request_changes","note":"..."}`. Requesting changes requires a note and keeps the staged version for the author. Rejecting discards the staged version and records the decision. Approval publishes the staged version with `wp_update_post`; submitters cannot approve their own submissions.

For post REST responses, users who can edit the post also receive an `approval` object containing the workflow `status` and any `review_feedback`.