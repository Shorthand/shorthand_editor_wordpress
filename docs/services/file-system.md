---
title: File system service
purpose: How the plugin writes story files into the WordPress uploads directory on any host, disk or object store.
updated: 2026-12-07
---

# File system service

Every file operation in the story publish path goes through
`Shorthand\Services\Files`. Calling code asks for a publish; it never names a
path, opens an archive, or chooses between hosts.

There is one implementation of the uploads directory, used everywhere. It is
the implementation an object store needs, and an ordinary disk tolerates it
without noticing.

`Shorthand\Services\PostAPI` receives a
`Shorthand\Services\Files\BundleStore` as a constructor argument and calls no
file system function directly.

## Classes

Source: `php/src/lib/Services/Files/`.

| Class | Role |
| --- | --- |
| `Shorthand\Services\Files\Uploads` | The interface: `write()`, `read_into()`, `delete()`, `make_dir()`, `key()` |
| `Shorthand\Services\Files\WpUploads` | The only store implementation, over `WP_Filesystem` |
| `Shorthand\Services\Files\LazyUploads` | Applies the `theshed_uploads` filter on the first file operation, then forwards every call to the store it chose |
| `Shorthand\Services\Files\FileSystem` | Boots `WP_Filesystem` once, and nothing else |
| `Shorthand\Services\Files\BundleStore` | Opens a bundle for a post, validating the story ID |
| `Shorthand\Services\Files\Bundle` | One story's files: paths, publish, delete |
| `Shorthand\Services\Files\Download` | The chunks of one transfer, until the archive is assembled |
| `Shorthand\Services\Files\Staging` | A scratch directory on local disk, for one request |
| `Shorthand\Services\Files\Archive` | A story ZIP: index, documents, unpack |
| `Shorthand\Services\Files\Manifest` | The name, size, and CRC32 of every bundle file |

## The five operations

`Uploads` offers five calls and no way to ask what is present.

| Call | Contract |
| --- | --- |
| `write( $source_path, $dest_path )` | Copies a local file into uploads, overwriting. Returns `true`, `false`, or a `WP_Error` the host named |
| `read_into( $path, $local_path )` | Appends a file held in uploads to a local file |
| `delete( $path )` | Removes one named file |
| `make_dir( $path )` | Creates a directory and its parents, or reports success without acting |
| `key( $path )` | The name the store files `$path` under. Two paths with one key are one file. Touches no file |

`read_into()` is the only read, and downloaded chunks are the only thing it
reads. Nothing else in the plugin reads a file back out of uploads.

## Decision: one uploads implementation, no host detection

Nothing in this plugin asks what host it is on. There is no scheme test, no
`VIP_GO_APP_ENVIRONMENT`, no plugin sniffing, no allowlist, and no vendor name
outside a documentation comment. `Shorthand\Tests\Services\FilesTest` asserts
this by scanning the source.

The behaviours an object store forces are all safe on a disk:

| Behaviour | On an object store | On a disk |
| --- | --- | --- |
| Delete by manifest, never by listing | Required; a directory cannot be listed | Correct; the manifest names every file the bundle holds |
| Never call `rmdir()` | Required; it does not work | Leaves empty directories, which cost nothing |
| Unpack locally, then copy | Required; `ZipArchive` ignores stream wrappers | One extra local copy, on a local disk |
| Skip files whose size and CRC32 match | Saves an HTTP round trip each | Saves a disk write each |
| Treat a refused write as an author-facing error | Required past 2000 modifications | Never fires; the match cannot succeed |

An implementation per host would be two code paths, one of which nobody runs
locally, differing in the step most likely to corrupt a story. One path that is
correct on the stricter host is worth more than an optimisation for the looser
one.

The earlier design selected a `RemoteFileSystem` by testing
`wp_upload_dir()['basedir']` for a URL scheme. It was removed with the
implementations it selected.

## Decision: boot WP_Filesystem lazily

`FileSystem::boot()` is not called when a service is constructed. Booting
`WP_Filesystem` loads an admin include, raises the memory limit, and can ask
for credentials; services are constructed on every admin request.

The boot happens on the first call that touches `$wp_filesystem`, and
explicitly in `Staging::open()`, where a publish starts its local work and the
memory raise must come before extraction.

`FileSystem` holds a static flag and the connected instance. It is not a
service, is never injected, and carries no host knowledge.

`FileSystem::boot()` returns `null` unless `WP_Filesystem()` answers `true`.
Core assigns the transport before it connects, so after a failed FTP
connection `$wp_filesystem` still holds an object; it is not returned. The
flag is set on the first call, whether the boot works or not, so a failed
boot is not tried again in the same request. Credentials arrive with a new
request, never part way through one, so a second try would only print the
`request_filesystem_credentials()` form again. The form is printed only on an
interactive admin page. In a REST, cron, AJAX or WP-CLI request it is asked
for and its output thrown away, because the HTML would corrupt the response.
`WpUploads::write()` turns `null` into a `WP_Error` naming the file it could
not write; `read_into()`, `delete()` and `make_dir()` return `false`, so
`PostAPI::pull_story_begin()` records no pull it could not serve.
`Staging::open()` returns `null` rather than create a directory nothing could
remove, and `Bundle::publish()` turns that into a `WP_Error`. An unreachable
file system is a publish error the author sees, not a fatal.

`Staging::discard()` answers `false` when the staging directory stays, and
`Bundle::publish()` reports it through `_doing_it_wrong()`. The publish still
succeeds: the story is already in uploads. The directory name is random and
recorded nowhere, so the report is the only record that the directory was left.

## Decision: resolve uploads on first use

`theshed_uploads` is applied once per request, on the first `Uploads` call,
through `LazyUploads`. `Dependencies::get_post_api()` builds `PostAPI` with a
`LazyUploads`, and applies no filter. `Dependencies::resolve_uploads()` applies
the filter when `LazyUploads` first needs a store.

Building `PostAPI` used to apply the filter. In an admin request,
`Dependencies::get_admin()` builds `PostAPI` at `plugins_loaded` priority 10,
as a constructor argument of `AdminController`. A sidecar that adds its filter
after `plugins_loaded` priority 10 was missed, with no warning, and these
admin-request operations used the local folder instead of the sidecar's
store:

- `PostAPI::pull_story_begin()` calls `sweep_story_pulls()`, which deleted old
  chunks locally only.
- `pull_story_begin()` calls `Download::start()`, which checked `make_dir()`
  on the local folder. A read-only local disk blocked a publish the store
  would accept.
- A permanent delete from wp-admin ran `before_delete_post`, then registered
  by `Editor` and now by `BundleCleanup::before_delete_post()`. It deleted the
  bundle locally only.

Cron and front-end requests were not affected: `Cron` and `LivePreview` call
`Dependencies::get_post_api()` only inside their hook callbacks.

Rejected designs:

- **Build `PostAPI` lazily, or set it on its dependents later.** It risks two
  `PostAPI` instances, and `AdminController` copies `PostAPI` into five objects
  at `admin_init`.
- **A callable in `BundleStore`.** It changes six test call sites for the same
  effect.
- **Resolve `Uploads` on the `init` hook.** Every request pays to build the
  decorator, though most requests touch no story file. A filter added on
  `init` at a later priority is missed again. A miss at a fixed time is the
  bug this decision removes.

## Rules for resolving uploads on first use

A sidecar adds `theshed_uploads` before `init`. `resolve_uploads()` reports a
call before `init` through `_doing_it_wrong()`, and goes on. Every file
operation already runs after `init`, so the rule costs no current code path.
`did_action( 'init' )` counts `init` from the moment it starts, so a call
during `init` is not reported. The message is not translated, because
translations load at `init`.

One `Uploads` per request. `LazyUploads` keeps the store it chose, so a
decorator is built once and used for every operation in the request.

A `theshed_uploads` value that is not an `Uploads` is reported through
`_doing_it_wrong()` and replaced by `WpUploads`. A silent fallback would hide
a broken sidecar, the same way the original bug did.

One `PostAPI` per request, built at once. `PostAPI` is not made lazy or
replaced after construction. `PostAPI::store_story_text()` sets a
`storing_text` flag, and `Editor` reads it through `is_storing_text()` on its
own copy, so the guard needs a single instance. Changing the store changes
only `Uploads`.

A sidecar whose filter throws or is slow fails on the first file operation:
a publish, a preview or a delete. It no longer fails on every admin page load.

## Decision: nothing enumerates or removes a directory

No `scandir()`, `glob()`, `opendir()`, `readdir()`, `list_files()`, `dirlist()`
or `rmdir()` appears in `Shorthand\Services` or `Shorthand\Services\Files`.
`Shorthand\Tests\Services\FilesTest::test_nothing_enumerates_or_removes_a_directory`
asserts it, ignoring comments.

Every file the plugin has to find again is named, not discovered:

| Files | Named by |
| --- | --- |
| Bundle files, on republish and on delete | `story_manifest` post meta |
| Download chunks, on assembly and on cleanup | `story_pulls` post meta, as a count |

An empty directory is therefore never removed. Chunks are named beside the
bundle directory rather than inside a directory of their own, so that a
download leaves nothing behind that would have to be removed.

One exception lists a directory. A story last published by plugin 1.0.7 or
earlier has no `story_manifest`, and its files are on local disk, where
`master` removed them by deleting the tree. For a post with `story_body` and
no `story_manifest`, `Bundle::listed()` walks the bundle with
`RecursiveDirectoryIterator`, on a permanent delete and on the first
republish. It runs only when the uploads base is not a stream, and only when
the bundle's real path is exactly the real base plus
`/shorthand/{post_id}/{story_id}`, so a link cannot lead it into another
folder. Links inside the bundle are skipped and not followed.

On a permanent delete, `Bundle::delete_legacy_files()` deletes each listed
file directly with `wp_delete_file_from_directory()`, not through `Uploads`,
because 1.0.7 wrote them to local disk, never to a sidecar's store. Empty
directories stay. After the first republish, the files are in the manifest
and go through `Uploads` like any other.
`FilesTest::test_only_the_legacy_delete_lists_a_directory` asserts that
`Bundle.php` is the only file that lists one.

## A legacy story after a republish

The first republish of a story last published by plugin 1.0.7 or earlier
records the files 1.0.7 left as its `story_manifest`, before it copies
anything. `Bundle::unpack()` lists the bundle with `Bundle::listed()`, under
the same guards as the delete, and `Bundle::listed_manifest()` reads each
file's size and CRC32. From then on the story has an ordinary manifest:

- A failed copy adds the files it wrote, so the manifest still names every
  file, through any number of failed attempts.
- A successful copy prunes the 1.0.7 files the new export dropped, as
  `Manifest::removed()` does for any republish.
- `Bundle::delete()` removes every file the manifest names.

The listed sizes and CRC32s never let a file be skipped. A 1.0.7 post has no
`story_store`, so its republish writes every file, and the next `commit()`
replaces the manifest. A size or CRC32 that cannot be read is stored as 0.

Reading every file costs about 3 ms per MB on a fast host with the files in
memory, once per 1.0.7 story. The delete needs only names, so it reads no
file. On a stream uploads base nothing is listed, so neither step applies.

## The manifest is the only record

`story_manifest` post meta names every file a bundle holds.
`Shorthand\Services\Files\Bundle::prune()` and `Bundle::delete()` work from it
alone, so a file the manifest does not name can never be removed. Four rules
follow.

A skip trusts the manifest only for the store it was written to.
`Bundle::commit()` also writes `story_store`, the bundle's `url()`.
`Bundle::unpack()` passes the stored manifest to `Bundle::copy()` only when
`story_store` equals the current `url()`. Otherwise every file is written
again. Without this rule, a republish after a change of URL, such as a sidecar
that serves from a bucket turned on, skips every unchanged file, and the new
store never gets them. The prune always uses the stored manifest, because the
files it names may still be at `path()`. A failed copy to another store marks
the old `story_store` with `incomplete` before it merges the files it wrote
into the manifest. Those checksums describe files in the new store, so the
mark stops any later publish, in either store, from trusting them; the next
`Bundle::commit()` replaces the stamp. A store change that keeps `url()` is
not seen on purpose. See the section "A new uploads base under the same URL".

A failed copy records what it already wrote. `Bundle::copy()` attaches the
entries written before the failure to its `WP_Error` as `partial_manifest`, and
`Bundle::unpack()` merges them into the stored manifest before returning that
error. Without the merge those files are named by nothing and stay in uploads
for good.

An entry stored without `size` or `crc` is reported through
`_doing_it_wrong()`. `Manifest::from_meta()` drops the entry, and the file it
named becomes unreachable the same way. An absent or non-array meta value stays
silent: a first publish after an upgrade legitimately has no manifest.

`Bundle::commit()` writes the manifest, and
`Shorthand\Services\PostAPI::publish_story_bundle()` calls it last, after the
story's documents are stored. A failure while storing the documents therefore
leaves the previous manifest in place, still naming the previous bundle in
full.

## Forcing a full republish

Returning a story's post to draft and publishing it again writes every file.
This is how an editor forces a full republish. The files are not deleted.

`Shorthand\Services\BundleCleanup` hooks `transition_post_status` in every
request. When a story post moves from `publish` or `future` to any other
status, it calls `Shorthand\Services\PostAPI::unpublish_story()`, which calls
`Bundle::invalidate()`. That adds `stale` to `story_store`. A stale stamp
equals no `stamp()`, so the next `Bundle::unpack()` skips nothing, and the next
`Bundle::commit()` writes a fresh stamp. The prune still uses the stored
manifest, so files that left the story are still removed. `Bundle::delete()`
does not read `story_store`, so it is unaffected.

The publish after that one skips unchanged files again. A story with no
`story_store` gets none: without a stamp, every file is written anyway.

## A new uploads base under the same URL

A change of uploads base that keeps `url()` is not a change of store. Keeping
each story file at the same path inside uploads is the admin's job. The plugin
stores no bundle path and deletes nowhere but the current `path()`.

A publish writes `url()` into the story's HTML, so the plugin owns the files
at `url()`. When the base moves under the same URL, the web server serves that
URL from the new base, so the story works only once the admin has put its
files there. When the URL changes too, the admin copies the files and replaces
the old URLs saved in each story post's meta. See the section "Moving story
files to a bucket". Either way the files end up at
`path()`, which is always the uploads base plus
`/shorthand/{post_id}/{story_id}`. So `story_store` holds only `url()`, and
`Bundle::unpack()` goes on skipping unchanged files after such a move. The
same holds when a sidecar adds a destination under the same URL, such as
WP Stateless backup mode adding a bucket.

`Bundle::delete()` and the prune remove files at the current `path()` only.
Files left under an earlier base belong to the admin who moved it, with the
rest of the old uploads directory. Three reasons:

- A database clone, such as staging, keeps the post meta. A recorded path
  would let a staging site that can write to production's uploads delete
  production's files.
- On release-directory deploys, such as Trellis or Capistrano, `basedir`
  changes on every deploy while each release's uploads is a link to one shared
  directory. The old and new paths name the same files, so deleting the old
  path would delete the live story's files.
- An orphan is the cheaper failure.

## Moving story files to a bucket

When a storage plugin starts serving uploads from a bucket, the admin moves
each story's files. The plugin deletes only through `Uploads`, so it does not
delete files from a store it no longer writes to.

A publish bakes the bundle's `url()` into the story post's meta:

| Key | Holds |
| --- | --- |
| `story_body` | Asset URLs in the article markup the page is built from |
| `story_head` | Asset URLs in the `<head>` markup |
| `story_store` | The bundle URL of the last full write |

No file path is stored. The admin moves each story one of two ways:

- **Full republish.** Return the post to draft and publish it again. The
  publish writes every file to the bucket and the new URLs into all three
  keys. See the section "Forcing a full republish".
- **Copy.** Copy all the story's files to the bucket. If the public URL
  changes, the admin must also migrate the URLs baked into `story_body` and
  `story_head`, for example with `wp search-replace`, or make the old URLs
  serve the bucket copies. Otherwise the published story keeps loading its
  images, styles and scripts from the old origin. A `story_store` left at the
  old URL only makes the next publish write every file again.

The admin then checks that each story loads its images, styles and scripts,
and removes the old local `shorthand/` folder only if the storage plugin no
longer reads or writes there.

Files of a 1.0.7 story that the admin copied to a bucket, and that the new
export no longer has, stay after a delete, because a bucket cannot be listed.

## Archive entry names

`Manifest::from_archive()` validates every entry name in the story ZIP before
it becomes a path, directory entries included, because `Archive::unpack_to()`
extracts those too. It refuses a name that can reach outside the bundle: an
empty name, a null byte, a backslash, a leading `/`, a drive prefix such as
`C:`, or any `..` segment. A refused name returns a `WP_Error` that fails the
publish.

Entry names are received rather than generated, and are interpolated into the
bundle path the same way story IDs and nonces are. An unsafe name fails the
whole publish instead of being skipped: a skipped entry would leave the bundle
incomplete and the manifest naming a file that was never written.

A `.` or empty segment stays inside the bundle, so it is accepted.
`ZipArchive::extractTo()` resolves `assets/./theme.css` and `assets//theme.css`
to `assets/theme.css`, so the manifest keys each entry by that plain name: the
path the file lands at. When two entries name one plain path, the later entry
is the file extracted, and the manifest holds its size and CRC32. The Shorthand
story exports checked on 2026-10-02 use plain names only.

`Manifest::from_meta()` holds the names in the stored `story_manifest` to the
same rules, because `Bundle::prune()` and `Bundle::delete()` join each name
onto the bundle path. A stored name that fails them is dropped and reported
through `_doing_it_wrong()`, so no delete reaches outside the bundle; the file
it names, if any, is left alone. A stored name that passes is read back by its
plain name.

## Entry names that share a file

The store decides which entry names are one file, through `Uploads::key()`.
`WpUploads` folds case, so `assets/media/Photo.JPG` and
`assets/media/photo.jpg` are one file. A sidecar may return its own key, and
on a store that keeps case they are two files. `assets/./theme.css` and
`assets/theme.css` are one file on every store, because both land at one
path.

Shorthand archives are presumed never to hold two names for one file. If one
does, the publish goes on, because the fault is in the export. The plugin
publishes what the archive holds and tells the author:

1. `Bundle::publish()` reads the entry names from `Archive::names()`, and
   `Manifest::collisions()` groups them by the key of their plain name.
   `Bundle::publish()` returns each group of two or more as `collisions`.
2. `Shorthand\Services\PostAPI::publish_story_bundle()` stores the groups in
   the `story_update_warning` post meta key after the manifest is committed,
   as a `WP_Error` with code `collision`. A publish with no collisions removes
   the key.
3. The editor toolbar shows a notice while the warning stands, and names the
   files in its tooltip. A publish error or a publish in progress hides it.

Names that share a key are not rewritten while they collide. The manifest
keeps both, with two CRC32 values. The store keeps one file, holding whichever
was written last, so one name may show the other's content while the
collision stands.

Once an export drops a name from such a group, `Bundle::trusted()` drops the
whole group from the stored manifest before the copy. The names left in the
archive are then written again, even when their size and CRC32 match, so the
one file holds their content.

The warning and `Bundle::trusted()` stay as a guard. On a store that keeps
case, they fire only for names that differ by `.` or empty segments.

## Sidecar plugins

WP Stateless support is not in this plugin and will not be. A sidecar plugin
redirects, mirrors, or annotates uploads by decorating the `Uploads`
interface, not by hooking individual operations. The coupling is the three
named things in the table; nothing else crosses the boundary.

| Item | Owner | Shape |
| --- | --- | --- |
| `Shorthand\Services\Files\Uploads` | This plugin | Interface, five methods. Public from 1.1.0: a change to a signature, or a new method, is a breaking change to the sidecar and needs a major version note here |
| `theshed_uploads` | This plugin | Filter, applied once per request on the first file operation, through `LazyUploads`. Add it before `init`. Receives the default `WpUploads`; must return an `Uploads` |
| `theshed_get_story_url` | This plugin | Filter, already applied in `Bundle::url()`. Receives the local bundle URL; returns the URL a browser should use |

`theshed_uploads` covers every operation `Uploads` exposes, download chunks
included. `PostAPI::pull_story_chunk()` has the HTTP transport stream each
chunk into a local file from `wp_tempnam()`, then `Download::store()` writes it
to `Download::chunk_path()` through `Uploads::write()`, and deletes the local
file. `Download::store()` calls `Uploads::make_dir()` before each write and
ignores the result: a chunk can run on a server that lacks the directory made
when the pull began, and the write alone decides the outcome. `Staging::gather()` reads the chunks back through `Uploads::read_into()`.
A decorator therefore sees every chunk written and read, and uploads only ever
holds whole chunks. Chunks are in uploads, not the temp directory, because they
span WP Cron requests, and a temp directory is not shared between requests on
every host.

The experimental single-request download is the one exception. Its archive is
received into a local file and unpacked in the same request by
`Bundle::publish_archive()`, so it never passes through `Uploads`. A decorator
sees the bundle files written, and no chunk. See the section "Single-request
download" in `docs/flows/publishing.md`.

Rules that follow:

- This plugin never names a sidecar, a specific host, or a storage vendor.
  `Shorthand\Tests\Services\FilesTest::test_no_service_names_a_vendor` asserts
  this by scanning the source.
- A sidecar learns the local uploads prefix from `wp_upload_dir()`, not from
  this plugin. Paths cross the boundary as absolute strings and nothing else.
- Either plugin may be absent. This plugin without a sidecar writes wherever
  `wp_upload_dir()` points.

## Object store constraints

Observed on one host, WordPress VIP, where uploads are an object store behind
a PHP stream wrapper. These shape every decision above. Another object store
may differ. Case is one example: a store with case-sensitive keys keeps
`Photo.JPG` and `photo.jpg` as two objects. That is why the store states its
own rule through `Uploads::key()`.

| Operation | Behaviour |
| --- | --- |
| `scandir()`, `glob()`, `opendir()`, `list_files()` | Return an empty array or `false` |
| `rmdir()` | Does not work as expected. Clearest case in code: `Shorthand\Services\Files\Download::start()` |
| `mkdir()` | Returns `true` without creating a directory |
| `unlink()` | One HTTP `DELETE` per file |
| `rename()` | Implemented as copy then delete |
| `ZipArchive::extractTo()` | Uses native syscalls; ignores the stream wrapper |
| One path, more than 2000 modifications | Refused |
| File names | Case-insensitive on this host |

Reference: https://docs.wpvip.com/vip-file-system/media-uploads/

## Case and the manifest

The store decides whether case makes two names two files. `Uploads::key()`
states the rule. `WpUploads::key()` folds case, because it cannot know the
host, and folding is the safe default. A sidecar that writes to a store that
keeps case may return the path unchanged. A sidecar that writes to more than
one store folds when any of them ignores case, because `delete()` runs on
every store.

Files are stored under the exact names they have in the archive. `head.html`
and `article.html` already hold URLs with those names, so no file is renamed.
Shorthand archives are presumed never to hold two names with one key, so case
matters across publishes: one name in the stored manifest, one in the
manifest of the publish now running.

`Bundle::is_unchanged()` is a keyed lookup on exact names, which is safe on
every store. A file renamed only in case, `assets/media/Photo.JPG` to
`assets/media/photo.jpg`, is written under the new name, and the old name then
reads as departed.

`Manifest::removed()` keeps a stored name whose key matches the key of a name
in the new manifest. On a store that folds, the prune therefore never deletes
what the copy has just written. On a store that keeps case, the keys differ,
and the old file is deleted.

Wrongly folding costs an orphan: the old file stays, named by no manifest.
Wrongly not folding costs the story an asset, silently: a bundle is never read
back, and the next publish finds the name in the manifest with a matching size
and CRC32 and skips the write, so the file does not come back.

## Case in bundle paths

Case reaches no part of a bundle path above the file names. A bundle lives at
`shorthand/{post_id}/{story_id}`: `{post_id}` is digits, and `{story_id}` is
written once, by `Shorthand\Services\PostAPI::connect_story()`, which creates
the post it links. Two posts therefore cannot share one bundle, however their
story IDs are cased. The download nonce is `wp_rand( 10000, 99999 )`, so the
`.part` chunks beside the bundle carry no case either.

`Shorthand\Services\StoryId` declines `sanitize_key()` because it lowercases,
"which would merge two story IDs differing only in case". That is an argument
about the identifier, the value in post meta and in calls to the Shorthand
API. It is not about uploads, where the store decides.

## Reporting a refused write

`WpUploads::write()` turns a refused write into a `WP_Error` carrying a
`pretty` message for the author, which
`Shorthand\Services\PostAPI::set_story_update_error()` stores in
`story_update_error` like any other publish failure.

The refusal does not arrive as a status code. The uploads host's API client has
no branch for it: it returns a generic `upload_file-failed` error with the
status embedded in the message as `(response code: 405)`.
`WP_Filesystem::copy()` leaves that error on its public `errors` property and
answers false. `WpUploads::is_write_cap_refusal()` reads it there, and is the
only place in this codebase that depends on that text. When the match fails,
the plain write failure surfaces unchanged.

`errors` is never cleared, and `FileSystem::boot()` returns one instance per
request. `WpUploads::write()` therefore counts the `upload_file-failed`
messages immediately before `copy()` and matches only the messages that write
added. A plain failure after an earlier refusal reads as a plain failure.

The match runs on every host. On a host that cannot produce this error it
cannot succeed, so it costs one string comparison per failed write and needs no
host test to guard it.

The 2000-modification limit is documented; the status code is not. It appears
in no WordPress VIP document and in no line of `vip-go-mu-plugins`. Treat `405`
as observed rather than promised, which is why a failed match must stay
harmless.

Do not read the refusal from `error_get_last()`. A PHP warning carrying this
message is raised only by the `vip://` stream wrapper, on direct writes with
`file_put_contents()` and `fwrite()`. Every write in this plugin goes through
`WP_Filesystem`, which reaches the host's API client without the wrapper.

Sources:

- https://docs.wpvip.com/vip-file-system/media-uploads/ — the 2000-modification limit.
- https://github.com/Automattic/vip-go-mu-plugins/blob/35ff0ddaa1d996d1adcff99e0fff35d59d051db7/files/class-api-client.php#L144 — `Api_Client::upload_file()` building the message.
- https://github.com/Automattic/vip-go-mu-plugins/blob/968d6196fe98dfd570e09a6271f34b2bb84d085e/files/class-wp-filesystem-vip.php#L243-L247 — `WP_Filesystem_VIP::copy()` leaving it on `errors`.
- https://github.com/Automattic/vip-go-mu-plugins/blob/9e4e16ee1b03519883166d9d5febdaa3b32bc895/files/init-filesystem.php#L26-L45 — the host installing `WP_Filesystem_VIP` as `$wp_filesystem`.
- https://github.com/Automattic/vip-go-mu-plugins/blob/0f890e4d326833a6e23514442f4113d7fc6d41e0/files/class-vip-filesystem-local-stream-wrapper.php#L412-L417 — the stream wrapper path, which this plugin does not use.

## Testing without an object store

`Shorthand\Tests\Support\FakeUploads` implements `Uploads` as an in-memory
object store: keys and bytes, no directories, and counters for writes, deletes
and `make_dir()` calls. `fail_writes( $error, $after )` makes every write after
the first `$after` return a given `WP_Error`, which is how a partial copy is
staged. Its `key()` folds case, as `WpUploads::key()` does, and two paths
with one key are one object, so a write under one name replaces the bytes a
write under the other left. The object keeps the path it was first written
under. `new FakeUploads( false )` stands in for a store that keeps case.

`Shorthand\Tests` boots no WordPress. `php/tests/bootstrap.php` stubs what the
file system path needs, including `tests_wp_set_filesystem_available()` for a
boot that finds no `WP_Filesystem_Base`, `tests_wp_set_copy_failure()` for a
plain copy failure that leaves `WP_Filesystem::errors` untouched, and
`tests_wp_doing_it_wrong()` for the calls `Manifest::from_meta()` makes.

The counts are the assertion that matters. A republish with no edits performs
no writes and no deletes, whatever the size of the story. See
`Shorthand\Tests\Services\PostAPIUnpackTest`.
