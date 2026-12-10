---
title: Publishing a story
purpose: The end-to-end path from a Shorthand story archive to a rendered WordPress post.
updated: 2026-12-07
---

# Publishing a story

Publishing downloads a story archive from Shorthand in chunks, unpacks it, and
copies only the changed files into the uploads directory. It is driven by
WP-Cron and is always asynchronous.

Entry point: `Shorthand\Services\PostAPI::pull_story_begin()`, scheduled from
`Shorthand\Admin\Editor::wp_insert_post_data()`.

## When a pull is scheduled

`Shorthand\Admin\Editor::wp_insert_post_data()` runs on every save of a story
post. It schedules a pull only in these cases, and only while the auth state
is `connected`:

| Save | Pull |
| --- | --- |
| Status moves into `publish` or `future` from any other status | Always |
| Already published, `story_update_error` post meta is set | Always, as a retry |
| Already published, `story_version` post meta is absent | Always |
| Already published, the `story_update` post meta holds progress | Never; the pull in flight is left to finish |
| Already published, Shorthand reports a different `contentVersion` | Always |
| Already published, Shorthand reports the same `contentVersion` | Never |
| Already published, the version check itself fails | Always; the pull reports the real failure |
| Status leaves `publish` and `future` | Never |

The content version is read from `GET /v2/stories/{id}/settings` by
`Shorthand\Services\Shorthand::get_story_version()`. That request generates no
archive, so it does not count against the workspace's concurrent build cap.

## Decision: a save without a connection blocks one thing only

When the auth state is not `connected`, a save writes every WordPress property
as normal: title, slug, author, excerpt, featured image, taxonomies, custom
fields, publish date, and status. No `story_update_error` is written and
`post_status` is not rewritten, with one exception.

The exception is a status moving into `publish` or `future` on a post whose
`story_body` post meta is empty. There is no bundle to serve, and none can be
fetched, so the save records an `auth` error reading "Cannot fetch the story
content from Shorthand" and restores the prior status through
`Shorthand\Services\PostAPI::get_restore_status()`.

A draft whose `story_body` is present publishes while disconnected, without a
pull. Its `story_version` stays absent, so the next connected save pulls a
fresh bundle.

Unpublishing never needs a connection.

## Decision: the title always saves, and Shorthand catches up

The WordPress title is the one property Shorthand also holds. A title change
is handed to `Shorthand\Services\StoryTitleSync::push()`:

- Connected and accepted: sent to `POST /v2/stories/{id}/settings`.
- Disconnected, or refused: held in `story_title_pending` post meta and shown
  in the editor toolbar as a known divergence.

A held title is pushed again on the next save of that post while connected,
and by `Shorthand\Services\StoryTitleSync::sweep()` when the auth state
changes to `connected`, which the `shorthand_auth_state_changed` action
announces. The sweep pushes the post's current title, not the held one.

## Places

Four terms, each naming one thing, used nowhere else in this codebase with a
different meaning.

- **Chunks** — the downloaded archive fragments of one pull. In uploads, beside
  the bundle directory, at `shorthand/{post_id}/{story_id}_{nonce}_{N}.part`.
  Deleted when the pull ends, whether it succeeds or fails. They sit beside the
  bundle rather than in a directory of their own, because an empty directory
  cannot be removed on every host and every pull would leave one behind.

- **Staging directory** — the assembled archive and the unpacked tree for one
  pull. On the local disk returned by `get_temp_dir()`, at
  `sh_pull_{nonce}_{random}/`, holding `archive.zip` and `unpacked/`. Lives for
  one request, and is never readable by a later one. A staging directory the
  host will not remove is reported, and stays until the system clears its temp
  directory.

- **Bundle directory** — the published story files. In uploads, at
  `shorthand/{post_id}/{story_id}/`, one per story, overwritten in place on
  republish, kept until the post is deleted. Every file sits at the path the
  archive names.

- **Manifest** — the name, size, and CRC32 of every file in the bundle
  directory, stored in the `story_manifest` post meta key. Shape:
  `docs/models/story-post-meta.md`.

## Sequence

1. `pull_story_begin()` requests a download URL and creates the directory the
   bundle sits in. A `429` from Shorthand means the workspace is at its
   concurrent build cap; the publish fails at once, and the author chooses when
   to retry.
2. Successive WP-Cron events download 5 MB ranges. Each range is received
   into a local temp file and then written to its chunk file in uploads. A
   range request may take 30 seconds, and a file shorter than the range asked
   for fails the pull. See the section "Decision: a chunk request may take 30
   seconds".
3. On the final chunk, the chunks are concatenated into the staging directory.
4. The archive is unpacked into the staging directory.
5. The unpacked tree is copied into the bundle directory, skipping files whose
   name, size, and CRC32 match the stored manifest. A file is skipped only
   when `story_store` matches the bundle's current URL; otherwise
   every file is written.
6. Files present in the manifest but absent from the archive are deleted. The
   staging directory goes with them.
7. `story_head` and `story_body` post meta are written, with asset URLs
   rewritten.
8. The story's plain text is mirrored into `post_content` and `post_excerpt`,
   so core search and listing views have something to read.
9. `Shorthand\Services\StoryCover::sync()` fetches the story settings and,
   where the featured image rule allows, imports the cover into the media
   library and sets it as the featured image. See the cover section below.
10. `story_manifest` and `story_store` post meta are written, then
    `story_update_warning` is written or removed. See the section "Entry names that share a file" in
    `docs/services/file-system.md`.
11. The chunks are deleted, and the pull record with them.

Steps 3 to 6 are one call, `Shorthand\Services\Files\Bundle::publish()`, and
step 10 is `Shorthand\Services\Files\Bundle::commit()`. The experimental
single-request download replaces steps 2 and 3. See the section
"Single-request download".
`Shorthand\Services\PostAPI` names no path, opens no archive, and makes no
choice between hosts. See `docs/services/file-system.md`.

## Decision: a chunk request may take 30 seconds

`PostAPI::CHUNK_TIMEOUT` is 30 seconds, passed as the `timeout` of each range
request. The `theshed_story_download_timeout` filter changes it; the filter
receives the default and the bytes asked for.

WordPress core's default `timeout` is 5 seconds. With the cURL transport it
covers the whole transfer, so a 5 MB chunk would need 1 MB/s. 30 seconds needs
about 170 KB/s. WordPress VIP does not change the timeout of
`wp_remote_request()`; its 5 second cap applies only to
`vip_safe_wp_remote_request()`.

A longer timeout cannot be relied on. The host ends the whole PHP request at
its own limit, whatever the HTTP timeout says:

| Host | Limit on one request |
| --- | --- |
| WP Engine | 60 s |
| Pantheon | 120 s; 180 s for cron |
| Kinsta | 300 s |
| WordPress VIP cron | None; Cron Control runs each event through WP-CLI |
| Any PHP-FPM host | `request_terminate_timeout` |

30 seconds leaves room under 60 for the write to uploads. On VIP that write
is an upload with its own timeout of about 20 seconds for 5 MB.

The HTTP transport does not check its writes to the local file. A full disk
leaves a short file behind a `206`, so `PostAPI::check_received()` compares
the file size with the range asked for.

## Single-request download

Experimental, and off by default. Define `THESHED_SINGLE_DOWNLOAD` as `true`
in `wp-config.php` to turn it on. `Options::is_single_download()` reads it.
There is no settings screen control.

The first WP-Cron event asks for the whole archive with no Range header, with
a timeout of `PostAPI::ARCHIVE_TIMEOUT`, 300 seconds, which matches core's
`download_url()`. The archive is received into a local temp file, checked
against the size from the `HEAD` request, and published by
`Bundle::publish_archive()` in the same event. The temp file is deleted
whether or not the publish succeeds.

The request nonce is checked again once the archive has arrived. A publish
begun during the download owns the bundle and the post's progress, so the
older pull returns without publishing. The check drops the cached post meta
first: without a persistent object cache, the value read when the event began
would otherwise be read again.

The archive never goes into uploads. Reading it back would load it whole into
memory, and the temp directory is not shared between cron events on every
host, so the download and the publish must be one request.

Use it only where cron has no limit on run time, such as WordPress VIP. A host
with a 60 second limit ends the request before a large story arrives. A pull
that stored a chunk before the constant was set finishes in chunks.

## Decision: unpack into a local staging directory, then copy

`ZipArchive::extractTo()` uses native syscalls and ignores PHP stream wrappers,
so it cannot write into an object store at all. Extracting locally first also
makes the copy step a plain file-to-file copy on every host.

This is unconditional. There is no option to extract straight into the bundle
directory, and no host test that would decide when to. One publish path is
worth more than an optimisation that only an ordinary disk could take.

## Decision: the manifest is a copy diff, not a deletion ledger

Step 5 compares the archive manifest against the stored manifest per file:

| Case | Action |
| --- | --- |
| Name, size, and CRC32 all match | Skip |
| CRC32 differs | Overwrite |
| Absent from the stored manifest | Write |
| Absent from the archive | Delete |

CRC32 with size detects change between two exports of one story. It is not a
security boundary.

An absent manifest means copy every file. That is the state after upgrading
from a plugin version that did not write one, and it needs no migration.

`Shorthand\Services\Files\Manifest::from_archive()` builds the archive side
from `ZipArchive::statIndex()`, which returns name, size, and CRC32 without
extracting.

## Decision: write the manifest after the copy, never before

Step 10 follows steps 5 and 6, and a failed copy returns before it. A stale
manifest causes over-copying, which is safe. A manifest written early would
claim files were copied when they were not, and the next publish would skip
them permanently.

Step 10 also follows steps 7 and 8, so a failure while storing markup leaves the
previous manifest in place and the next publish copies the bundle again. That is
the safe direction.

A copy that fails part way is the one manifest write that does not come last:
`Bundle::unpack()` commits the stored manifest merged with the entries it did
write, carried on the `WP_Error` as `partial_manifest`. Those files are on the
host, so the next publish is right to skip them.

## Decision: keep every file at the path the archive names

The documents stay at the bundle root, beside the rest of the export, and a
path the host refuses after 2000 modifications is an accepted limit.

The bundle path is a function of `(post_id, story_id)`, both fixed for the life
of the post, so a republish writes the same paths again. A remote uploads host
refuses a path after 2000 modifications. The copy diff writes a path only when
its size or CRC32 changed, so a path accrues a modification each time
Shorthand re-exports it with different bytes.

Plugin versions 1.0.8 to 1.0.11 moved `article.html` and `head.html` under
`docs/{nonce}/`, a new path each publish, so that those two never reached the
limit. That was reverted, for two reasons:

- Most files at the root of an export change on every publish, not just the
  two documents. Moving two of them moves the limit nowhere.
- Shorthand gives no contract on what the root of an export holds, so no list
  of files to move can be complete.

A bundle written by 1.0.8 to 1.0.11 needs no migration. Its stored manifest
names `docs/{nonce}/article.html` and `docs/{nonce}/head.html`; the next
publish writes the root documents, and `Manifest::removed()` deletes the
`docs/{nonce}` pair.

Nothing in this plugin reads the documents back from disk — their content is
stored in `story_head` and `story_body`. They are written because their path is
the third argument of the `theshed_post_process_body` and
`theshed_post_process_head` filters.

A republish of an unedited story writes nothing and deletes nothing, whatever
the size of the story. See `Shorthand\Tests\Services\PostAPIUnpackTest`.

## Cover image

Step 9 runs `Shorthand\Services\StoryCover::sync( int $post_id, string $story_id )`
inside `Shorthand\Services\PostAPI::publish_story_bundle()`. It never fails
the publish: a settings call, download, or sideload that fails leaves the
featured image as it was, and the next pull tries again. A save that schedules
no pull, as listed in "When a pull is scheduled", does not retry the cover.

The rule: the plugin writes the featured image only when it set the current
one, or when there is none. The five states and the two meta keys behind them
are in `docs/models/story-post-meta.md`.

The import, when it runs:

1. Refuse a cover whose `mime` is not `image/*`, or whose `size` is over the
   `theshed_cover_max_bytes` filter value, 20 MB by default.
2. Require `wp-admin/includes/file.php`, `media.php`, and `image.php`, which
   WP-Cron does not load.
3. `download_url()` to a temporary file, then `media_handle_sideload()` into
   the media library, attached to the post. A failed sideload deletes the
   temporary file.
4. Set `_wp_attachment_image_alt` from `meta.description`, when present.
5. `set_post_thumbnail()`, then write `story_cover` and `story_cover_attachment`.
6. `wp_delete_attachment( $previous, true )` when the plugin's earlier
   attachment was still the featured image. This runs after the thumbnail
   moves, because deleting an attachment clears every `_thumbnail_id` that
   still points at it.

The featured image lands after the post is already live, on the WP-Cron tick
that finishes the pull. A listing rendered in between shows no featured image.

### Local development

`download_url()` uses `wp_safe_remote_get()`, which refuses the Docker
environment's API on three counts: `host.docker.internal` resolves to a
private address, port 9443 is not on WordPress's safe port list, and the
ministack certificate is self-signed. Story content downloads use
`wp_remote_get()` and are not checked.

`Shorthand\Plugin\DevHttp::register()`, called from `Shorthand\Plugin::init()`,
adds the `http_request_host_is_external`, `http_allowed_safe_ports`, and
`https_ssl_verify` filters for the host and port in `THESHED_API_URL`. It
registers nothing unless `THESHED_NO_SSL_VERIFY` is true, which only
`docker-compose.yml` sets. Keep `download_url()`: the cover URL comes from an
API response, and the safe transport is what stops it reaching internal
addresses in production.

### Editor panel

In the classic editor, `Shorthand\Admin\Editor::admin_post_thumbnail_html()`
rebuilds the Featured image box with two tabs. "Shorthand cover", shown by
default, carries the cover image, a message saying what the next publish will
do, and a "Use story cover now" button. "Featured image" carries core's own
markup: the current featured image, the Set and Remove links, and the
`_thumbnail_id` form field. The first tab lays its image out as core lays out
the featured image, a paragraph holding an image with width and height
attributes, so when the featured image is the story cover, switching tabs
does not move the picture.

The box renders from `story_cover`. The client module
`src/post-shorthand-story/coverPanel.ts` then calls
`wp_ajax_shorthand_get_story_cover` once, sending the form's `_thumbnail_id`
as `thumbnail`, and repaints the first tab with the cover Shorthand reports
now. Core replaces the whole box when the author sets or removes a featured
image, passing the unsaved choice to the filter; the client then shows the
"Featured image" tab and refreshes again.

"Use story cover now" posts `wp_ajax_shorthand_import_story_cover`, which
checks the nonce and `Shorthand\Services\Permissions::can_pull_story()`, then
runs `Shorthand\Services\StoryCover::sync()` with `$replace = true`. The
import is saved at once, including `_thumbnail_id`. The client then calls
`wp.media.featuredImage.set()` with the new attachment so core redraws its
tab and the form field matches; a later save of the post cannot revert it.

Every panel payload carries `thumbnail`, the saved featured image ID. When
the story state poll in `src/post-shorthand-story/hooks/useStoryState.tsx`
sees a pull it was watching end, it fires the `shorthand:pull-ended` event
on `document`. The cover module then refreshes without the `thumbnail`
parameter, so the state is judged against what the pull saved, and calls
`wp.media.featuredImage.set()` when the saved ID differs from the form's.
The chosen tab stays as it was. The event fires on a failed pull too; the
refresh then shows the unchanged state.

## Pull tracking

Uploads cannot be listed, so the `story_pulls` post meta key records what each
pull left behind: a chunk count per request nonce.

- `pull_story_begin()` sweeps every entry, deleting chunk `0` to `{count-1}` by
  name, then records its own. The sweep runs before the new pull writes
  anything, so an entry that shares the new nonce holds only stale chunks.
- `pull_story_chunk()` raises the recorded count after each chunk is stored
  and the nonce check passes.
  A chunk request that fails or returns other than `206` wrote only its local
  temp file, which is deleted, so uploads holds nothing for it. A write to
  uploads that fails may leave part of the chunk, which the count does not
  cover, so `pull_story_chunk()` deletes it through `Download::discard_chunk()`.
- A chunk superseded while it downloaded, by a newer publish or by the post
  leaving publishing, is stored but not yet counted. `pull_story_chunk()`
  checks the nonce again, clears its own progress, deletes the chunk through
  `Download::discard_chunk()` and returns `null`, so it schedules no retry.
  See § "Cancelling a chunk in flight".
- `pull_story_cleanup()` deletes the chunks and drops the entry, on both a
  successful and a failed pull.

Both call `Shorthand\Services\Files\Download::discard()`, which rebuilds the
chunk paths from the nonce and the count. An entry written by a plugin version
that stored `{path, files}` names chunks at the older layout, and is swept by
`Download::discard_legacy()` instead.

A superseded pull returns early without cleaning up. Its entry survives until
the next `pull_story_begin()` sweeps it.

A process that dies during a chunk request runs neither path. Its local temp
file is left for the system to clear. A process that dies while writing the
chunk to uploads leaves that chunk, named by no entry.

### Cancelling a chunk in flight

A worker never leaves a post showing the progress of a cancelled pull, and
never touches the progress of the pull that replaced it. The other side runs
in another request. The guarantee comes from one record, `story_update`, that
holds the nonce and the progress, and a compare-and-set on every progress
write.

`reset_story_pull_request_nonce()`, from `pull_story_begin()` and
`unpublish_story()`:

1. Overwrites `story_update` with a new nonce and the new pull's first
   progress, "Requesting story from Shorthand", or null progress when no pull
   follows.
2. If that write inserted a row, deletes the `story_update` rows with a lower
   `meta_id`.
3. Deletes the keys from before `story_update`: `story_update_nonce` and
   `story_update_state`.

`pull_story_chunk()`, after a chunk is stored:

1. Writes "Saving story to WordPress" through `set_story_update_progress()`.
   It drops the post meta cache, reads `story_update`, and writes it back with
   one UPDATE that matches the row read.
2. Checks the nonce in `story_update`. On a new nonce it deletes the chunk and
   returns `null`.
3. Records the chunk in `story_pulls`, then asks cron for a retry.

A reset before the worker's read makes step 1 skip, because the nonce
differs. A reset between the read and the write fails the compare. A reset
after the write replaces the progress the worker wrote. In each case the new
pull's progress stands. When two publishes start together, the last reset
owns the nonce and its progress, so an open editor goes on polling. Two
resets that both find no record, as the first after an upgrade from 1.0.11
can, each insert a row: readers take the newest, and its reset deletes the
older.

A cancel that lands after the check lets the worker record the chunk and
schedule one retry. The retry sees the new nonce and stops. The chunk
stays counted, and the next sweep deletes it.

### A progress write after the record is deleted

`set_story_update_progress()` never inserts. A `story_update` row deleted
between the worker's read and its write, as by a permanent delete, stays
deleted. `update_post_meta()` would insert on a missing row before comparing,
and bring the old nonce back, so the old pull would pass its next nonce check.

## Leaving publishing

When a story post moves from `publish` or `future` to any other status,
`Shorthand\Services\BundleCleanup::transition_post_status()` calls
`Shorthand\Services\PostAPI::unpublish_story()`. The hook is registered in
every request, from `Shorthand\Plugin\Dependencies::boot()`, so wp-admin,
REST, WP-CLI and wp-cron are all covered. It needs no connection.

`unpublish_story()` does three things:

1. Deletes `story_version`, so the next publish pulls.
2. Resets the nonce in `story_update`, so a pull in flight stops at its next
   step, and clears that pull's progress. A chunk request already in flight
   discards its chunk when it returns; see § "Cancelling a chunk in flight".
   `story_update_error` stays: a failed first publish sets it, then returns
   the post to draft.
3. Calls `Bundle::invalidate()`, which marks `story_store` stale, so the next
   publish writes every file.

The files stay in uploads. Returning a post to draft and publishing it again is
therefore how an editor forces a full republish. See § "Forcing a full
republish" in `docs/services/file-system.md`.

A pull already inside `Bundle::publish()` when the status changes still
finishes, and its `Bundle::commit()` writes a fresh stamp.

## Removing a bundle

Permanently deleting a story post runs
`Shorthand\Services\PostAPI::delete_story_bundle()`, which opens the bundle and
calls `Shorthand\Services\Files\Bundle::delete()`. First the chunks of every
pull still in flight, as `story_pulls` records them, are deleted, because
WordPress drops that record with the post. A chunk event already running
finds no nonce once WordPress has dropped the post meta, and deletes its
chunk. Only a chunk that passes its nonce check between the sweep and that
drop is left behind. Then every file the manifest
names is deleted, then the manifest and `story_store`. The manifest is the
record on every host. The one fallback is for a story last published by 1.0.7
or earlier, which has `story_body` and no manifest: on local disk only, its
bundle directory is listed and each file deleted. The first republish of such
a story records that listing as its manifest. See § "A legacy story after a
republish" in `docs/services/file-system.md`. Files are deleted at the
current bundle path only. Files left under an earlier uploads base are the
admin's. See § "A new uploads base under the same URL" in
`docs/services/file-system.md`.

`Shorthand\Services\BundleCleanup` registers the `before_delete_post` hook in
every request, from `Shorthand\Plugin\Dependencies::boot()`. It covers every
permanent delete:

- wp-admin, including admin-ajax and admin-post;
- wp-cron emptying the trash, through the `wp_scheduled_delete` event;
- REST `DELETE` with `force=true`;
- WP-CLI `wp post delete --force`.

WordPress drops the `story_manifest` post meta with the post. A delete the
hook missed would lose the only record of the files, and they would stay in
uploads for good. `BundleCleanup` builds `PostAPI` only for a story post with
a `story_id`.

Directories are left in place. They cannot be listed, so they cannot be known
to be empty, and an object store has none to remove.

A file absent from the manifest survives, unless the legacy walk finds it.

## Rejected designs

None of these is present in the code.

- **Versioned bundle directories.** A fresh directory per publish makes every
  file new, which defeats the copy diff at step 5. Versioning the documents
  alone gets the benefit without the cost, and is what the code does.

- **A second uploads implementation for ordinary hosts.** It would differ in
  the copy and delete steps, which are the steps most likely to corrupt a
  story, and only one of the two would ever run on a developer's machine. See
  `docs/services/file-system.md`.

- **WP Stateless support in this plugin.** It is a sidecar plugin's job, and
  the hooks it needs are published. See `docs/services/file-system.md`.

- **Per-file atomic replacement.** Copying each changed file to a temporary
  name and renaming it would remove the truncated-file failure mode, at the
  cost of a second cleanup path for abandoned temporary files.
