# VidCellar Lite 1.2.0 — Adaptive streaming & player performance

This note explains the design behind 1.2.0's two features and where each part lives in the code.

---

## Part 1 — Adaptive Bitrate Streaming (HLS)

### 1.1 Transcoding strategy

| Option | Good for | Costs / risks |
|---|---|---|
| **FFmpeg on the server** (default in Lite) | VPS and dedicated hosts, privacy-sensitive libraries, no per-minute fees | CPU-heavy. Shared hosting often lacks FFmpeg or disables `proc_open()`. You pay for disk and bandwidth. |
| **Cloud transcoding + webhook** (Bunny Stream, Cloudflare Stream, AWS MediaConvert) | Large libraries, shared hosting, global CDN delivery | Per-minute encode and storage fees. Needs an API key and a public webhook. The video leaves your server. |

VidCellar supports both through the same pipeline:

```
upload → MP4 fallback (VidCellar_Transcoder)
       → do_action('vidcellar_video_optimize_finished')
       → VidCellar_ABR::schedule()
            ├─ apply_filters('vidcellar_abr_dispatch', false, $video) === true  → cloud provider
            │       … provider encodes …  → POST /wp-json/vidcellar/v1/abr/webhook (HMAC-signed)
            └─ otherwise → local FFmpeg ladder (detached jobs + tick queue)
```

The MP4 is always built first. Every player keeps it as a fallback, so a failed, slow or unsupported HLS build never stops playback.

**Why one FFmpeg process per rendition, run one after another?** A single FFmpeg call with `-var_stream_map` encodes all renditions in parallel. That means 3–4× the RAM and CPU at once, and if one rendition fails the whole job fails. Running them one at a time keeps peak load at roughly one 1080p x264 encode, and a failure only affects one rendition.

**Why detached?** `proc_open()` launches a backgrounded shell (`setsid sh -c '… & echo $! > pid; wait $!; echo $? > exit_code' &`) and returns at once. The PHP request ends in milliseconds, so `max_execution_time`, PHP-FPM `request_terminate_timeout` and `memory_limit` never apply to a 40-minute encode.

### 1.2 Data model

`{prefix}vidcellar_videos` gains:

| column | meaning |
|---|---|
| `abr_status` | `not_started` · `queued` · `processing` · `ready` · `remote_processing` · `unavailable` · `error` |
| `abr_provider` | `local` or a provider slug sent by the webhook (`bunny`, `cloudflare`, …) |
| `abr_manifest` | `hls/{id}/master.m3u8` (relative, private) **or** an absolute `https://` URL (cloud) |
| `abr_error`, `abr_updated_at` | last problem and timestamp |

New table `{prefix}vidcellar_renditions` has one row per rung:

```
video_id, protocol('hls'), label('720p'), width, height,
target_kbps, bandwidth (measured PEAK bps), avg_bandwidth (measured),
codecs ('avc1.640028,mp4a.40.2'), playlist (relative path or https URL),
status (pending|processing|ready|error), attempts, pid, error,
started_at, finished_at
UNIQUE (video_id, protocol, label)
```

A custom table is used instead of post meta because the plugin's videos are not posts. It also lets the queue run indexed queries such as "how many renditions are processing site-wide?", which post meta cannot answer cheaply.

Files on disk are under the existing protected folder:

```
uploads/vidcellar-private/videos/hls/{video_id}/master.m3u8
uploads/vidcellar-private/videos/hls/{video_id}/720p/index.m3u8, init.mp4, seg_00000.m4s …
```

### 1.3 Encoding settings (`VidCellar_ABR::launch()`)

* **Ladder:** 1080p 5000k · 720p 2800k · 480p 1400k · 360p 800k. Rates are ×1.5 for sources above 30 fps. Rungs taller than the source are skipped, so nothing is upscaled. The rung applies to the **short side**, so a portrait 1080×1920 phone video gets a real "1080p".
* **Rotation:** ffprobe's rotation metadata swaps width and height before planning, because FFmpeg auto-rotates on decode.
* **Switchable segments:** `-force_key_frames expr:gte(t,n_forced*2) -sc_threshold 0` puts keyframes at the same timestamps in every rendition, so 6 s segments line up across qualities.
* **Constrained VBR:** `-b:v` plus `-maxrate 1.07×` and `-bufsize 1.5×`.
* **fMP4 (CMAF) segments:** HLS players can play them today, and a DASH `.mpd` can later point at the same files with no re-encode.
* **Accurate `BANDWIDTH`:** it is measured from the real segment sizes (peak), not taken from the target. Safari picks renditions from this value, and under-stating it causes stalls.
* **Start rendition:** the master lists a ≤720p variant first, because Safari starts with the first variant listed.

### 1.4 Job lifecycle and edge cases

A short tick job (`vidcellar_abr_tick`) runs every 20 s while a video is encoding. It uses Action Scheduler when available and WP-Cron otherwise, and the Videos admin screen also triggers a tick on every load.

| Situation | Detection | Handling |
|---|---|---|
| Two ticks at once | `add_option()` lock (atomic) per video | The second tick does nothing. A lock older than 120 s is treated as stale and cleared. |
| Another video is encoding | `COUNT(*) WHERE status='processing'` | Wait 60 s. The limit is set by `vidcellar_abr_max_concurrent_jobs` (default 1). |
| FFmpeg killed for running out of memory | `exit_code` = 137, or the PID is gone and there is no `exit_code` file | Retry up to 3 attempts. Retries use `-threads 1`. |
| Encode hangs (bad input, NFS stall) | `progress.txt` not updated for 5 min | Kill the process and retry. |
| Runaway encode | More than 6 h for one rendition | Kill it. This is fatal (no retry). |
| Disk would fill | `disk_free_space()` against an estimate (bitrate × duration × 1.2) | Fatal error with a clear message, before FFmpeg starts. |
| Server restart or container recycle | PID is gone and there is no exit file | Counted as a failed attempt, then retried. |
| A rung fails 3 times | `status=error` | Publish with the rungs that succeeded, and record "Published without: 1080p". |
| Every rung fails | — | `abr_status=error`. The player keeps using the MP4. |
| Source missing, unreadable, or audio-less | ffprobe | Clear error. The audio-less case is handled (`-an`, no `mp4a` in CODECS). |
| Host lacks FFmpeg, ffprobe, `proc_open` or a POSIX shell | `local_requirements()` | `unavailable`, with a checklist shown in Settings. |
| Rebuild while viewers are watching | — | `purge()` kills the job and removes files. Players fall back to the MP4 until the new master is published. |
| Video deleted | `vidcellar_delete_video()` | The HLS output is purged. The original upload is kept, as before. |

The master playlist is written to `master.m3u8.tmp` and then `rename()`d. Players therefore see either no ladder or a complete one, never a partial ladder.

### 1.5 Serving protected HLS (`VidCellar_HLS_Stream`)

* `?vc_hls=ID` serves the **master**. This is where access is checked (`vidcellar_hls_access` filter; Pro can deny viewers who have not bought the video) and where the view is counted. The response rewrites each variant URI to a signed URL.
* Rendition playlists and segments carry `vc_e` (expiry) and `vc_t` = HMAC-SHA256(`hls|id|expiry`, `wp_salt('auth')`). Checking them takes one hash and no database query, so a 2-hour film's ~1,200 segment requests stay cheap.
* Rendition labels must match `^\d{3,4}p$` and file names must match `^(init\.mp4|seg_\d{5}\.m4s)$`. Path traversal is impossible.
* Requests are answered on `init` (priority 1), before the main query and theme load.
* Segments reuse the existing Range-capable streamer (`206 Partial Content`).
* When a token expires (12 h by default, set by `vidcellar_hls_token_ttl`), segments return 403. The player reloads the master URL, which issues a fresh token, and resumes at the same position.

### 1.6 Cloud provider webhook

```http
POST /wp-json/vidcellar/v1/abr/webhook
X-VidCellar-Timestamp: 1791300000
X-VidCellar-Signature: hex(HMAC-SHA256(secret, timestamp + "." + raw_body))
Content-Type: application/json

{"video_id":12,"provider":"bunny","status":"ready",
 "manifest_url":"https://vz-abc.b-cdn.net/…/playlist.m3u8",
 "renditions":[{"label":"720p","width":1280,"height":720,"bandwidth":3100000,"codecs":"avc1.640028,mp4a.40.2"}]}
```

Requests whose timestamp is more than 5 minutes old are rejected, which stops replays. The secret is shown under **Settings → Adaptive streaming**. A minimal integration looks like this:

```php
add_filter( 'vidcellar_abr_dispatch', function ( $handled, array $video ) {
    $path = trailingslashit( vidcellar_storage_dir() ) . $video['video_filename'];
    $ok   = my_bunny_upload( $path, [ 'webhook' => VidCellar_ABR::webhook_url(), 'video_id' => $video['id'] ] );
    return $ok ? true : $handled;          // true = provider owns the job
}, 10, 2 );

// If the CDN needs token-signed URLs:
add_filter( 'vidcellar_remote_manifest_url', fn( $url, $video ) => my_bunny_sign( $url ), 10, 2 );
```

---

## Part 2 — Facade player and lazy loading

### 2.1 What the page contains before any interaction

```html
<div class="vc-player vc-player--facade" data-vc-facade data-hls="…?vc_hls=12" data-mp4="…?vc_stream=12" style="aspect-ratio:16/9">
  <button class="vc-facade" aria-label="Play video: …">
    <img class="vc-facade-poster" src="poster.jpg" width="1280" height="720" fetchpriority="high" loading="eager" decoding="async" alt="">
    <span class="vc-facade-play"><svg>…</svg></span>
  </button>
  <noscript><video controls preload="none" src="…"></video></noscript>
  <template class="vc-player-template"> …controls… </template>
</div>
```

* No `<video>` element, so there are no metadata or byte-range requests.
* No video element, playlist, or media-segment request.
* The controls sit in a `<template>`, which is inert: it is not rendered, laid out or scripted.

### 2.2 JavaScript flow (`assets/js/frontend.js`, no dependencies, deferred)

1. **IntersectionObserver** (`rootMargin: 300px`): just before a player scrolls into view, it swaps `data-src` into the poster `src`. If the browser will need hls.js, it starts loading the local player engine in the background. It still does not create a video element or request a playlist or media segment.
2. **Intent** (`pointerenter`, `focusin`, `touchstart`): ensures the HLS-engine warm-up has started, so the click feels instant.
3. **Click or Enter:** the script creates the `<video>`, clones the template, and attaches the best source:
   * native HLS (Safari, iOS, iPadOS): `video.src = master`, with zero extra JS;
   * otherwise MSE **and** H.264 support (checked with `isTypeSupported`, because some Chromium builds lack H.264): hls.js with `capLevelToPlayerSize`;
   * otherwise: progressive MP4.

   The poster facade is replaced by the player immediately after a click, so a slow source never traps the viewer on a loading spinner. The player retains the poster until its first frame; focus moves to the Play/Pause control.
4. **Recovery:** non-fatal hls.js errors are retried by hls.js itself. A protected local stream also has a same-token `/vcstream/` retry URL: if the site-root query route stalls or fails, the player switches to that clean route before considering MP4. This retains the same access checks and never exposes an encrypted-HLS video's MP4. A 403 refreshes the token, media errors get `recoverMediaError()` twice, and an unrecoverable failure falls back to MP4 at the same `currentTime` when a progressive source is permitted.

### 2.3 Core Web Vitals

* **CLS:** the box is sized by `aspect-ratio: 16/9`. This is set inline as well, so it holds even if the stylesheet arrives late. The poster has `width`/`height` attributes and is absolutely positioned. The injected `<video>` fills the same box, so the layout never moves. Measured CLS in headless Chromium: **0**.
* **LCP:** the first player on a page (and the main Watch-page player) uses an eager poster with `fetchpriority="high"`. The preload scanner finds it in the HTML, and it is a single JPEG rather than a video decode. Later players are lazy (`fetchpriority="low"` plus IntersectionObserver), so they never compete with the LCP image. Measured LCP element: `.vc-facade-poster`.
* **Page weight:** before the first click, a player costs one poster and roughly 9 KB of gzipped JS (shared by every player on the page). Previously, `preload="auto"` on the main player started pulling megabytes of video on page load, and the trailer's `preload="metadata"` cost a range request per player.
* **INP / TBT:** frontend.js is deferred. hls.js is never parsed on Safari, and elsewhere only after an intent signal.

### 2.4 Block and shortcode

* Block `vidcellar/video` (`blocks/video/block.json`, `editor.js` with no build step) is rendered in PHP by `VidCellar_Player::render_block()`. Its `style` handle lets block themes print the CSS in `<head>`.
* `[vidcellar_player id="12" title="yes" loading="auto|eager|lazy"]`.
* Classic themes: `has_block()` and `has_shortcode()` detection enqueues CSS in `<head>`.

---

## Part 3 — Hooks for storage add-ons (1.2.1)

| Hook | Type | Purpose |
|---|---|---|
| `vidcellar_hls_segment_url` | filter `($url, $video_id, $label, $file, $expires)` | Replace a segment URL in a rendition playlist (e.g. with a signed CDN URL). Playlists stay on WordPress so access is still checked per viewer. |
| `vidcellar_ensure_local_source` | action `($video, $path)` | Fired when the original upload is missing locally before encoding, so an add-on can download it back from cloud storage. |
| `vidcellar_abr_purged` | action `($video_id)` | Fired before local HLS output is removed (rebuild or delete). |
| `vidcellar_video_deleted` | action `($video_id, $video)` | Fired before a video row is deleted. |
| `vidcellar_admin_video_status` | action `($video)` | Print extra status (e.g. cloud offload) in the Videos list. |

VidCellar Pro 1.2 uses these hooks for Bunny.net, DigitalOcean Spaces, Amazon S3 and Cloudflare Stream offload.

---

## Part 4 — Player 2.0 (white-label player, chapters, subtitles, transcript, mini-player)

### 4.1 Files

| Path | Role |
|---|---|
| `includes/class-vidcellar-player-settings.php` | VidCellar → Player. One option (`vidcellar_player_settings`) registered with the Settings API; `sanitize()` whitelists/clamps every value. `css_vars()` prints the colours as CSS custom properties; `client_config()` feeds the JS. |
| `includes/class-vidcellar-player-tracks.php` | VidCellar → Captions & Chapters. Per-video JSON in the new `player_tracks` column (videos are table rows, not posts). Validates that subtitle/chapter files are `.vtt` and audio files are `audio/*`. `client_data()` → what the player receives. |
| `includes/class-vidcellar-player.php` | Markup: `.vcp-shell` › `.vcp-stage` › facade, plus the transcript slot. Config travels in `data-vcp-config` (JSON). |
| `assets/js/player/src/*.js` | Player modules (no dependencies, ES2017). |
| `tools/build-player.js` | `node tools/build-player.js` concatenates the modules into `assets/js/vidcellar-player.js` (+ `.min.js` when built with terser). WordPress loads the unminified file when `SCRIPT_DEBUG` is on. |
| `assets/css/player.css` | All `vcp-` styles. Every colour/size is a CSS variable. |

### 4.2 Module contract

```
VCP.use(name, setup(player))           // registered in file order, run on activation
player.addButton({key, side, order, icon, label, onClick})   // null if the admin hid `key`
player.addMenuPage({id, order, icon, label, visible(), valueLabel(), items(), select(v)})
player.tipHooks.push(time => 'text')   // scrubber tooltip
player.beforePlay.push(async () => tookOver)   // ads
player.on('tick'|'play'|'pause'|'seek'|'duration'|'qualities'|'audiotracks'|'captionchange'|'chapterchange'|'dock'|…)
```

### 4.3 Design decisions

* **Facade first.** Nothing changes for page weight: a player costs one poster until clicked. The transcript can be opened (and searched) before activation; it fetches only the `.vtt`, and clicking a line activates the player at that moment.
* **Own WebVTT parser.** Subtitles, chapters and transcript share `VCP.vtt`. Cues exist before playback, can be searched, and render identically everywhere. Disabled `<track>` elements are still added and switched on only during iOS native fullscreen (`webkitbeginfullscreen`), which cannot show overlays.
* **Quality.** hls.js levels are listed highest first; manual choice sets `hls.currentLevel` (immediate switch), Auto restores ABR (still capped to player size). Safari's native HLS exposes no levels, so the menu hides itself there.
* **Audio languages.** Preference: HLS alternate audio (hls.js `audioTracks`) → native `video.audioTracks` → Media Library files. External audio is a hidden `<audio>` element; the video is muted and the player's volume drives the audio element. Drift > 0.12 s is corrected by nudging the audio rate ±5 %; > 0.8 s (seeks) by re-seeking, at most every 2 s, so the audio never ping-pongs into re-buffering.
* **Protected audio languages.** `VidCellar_Audio_Stream`. On save, a picked Media Library file is moved to `vidcellar-private/videos/audio/{id}/{lang}-{random}.ext` and its attachment deleted. URLs are `?vc_audio=ID&vc_lang=xx&vc_e=EXP&vc_t=HMAC("audio|id|lang|exp")`; the token is checked first (no DB), then `vidcellar_audio_access` runs on every (range) request — Pro hooks its purchase check and short TTL (`vidcellar_audio_token_ttl`). `?vc_audio_url=ID&vc_lang=xx` returns a fresh `{url, expires}` after the same access check; the player calls it when a link is near expiry or fails. Stored paths are re-validated against `audio/{id}/…` and `realpath()` inside the audio folder; posted mime/size/path are never trusted.
* **Mini-player.** IntersectionObserver on `.vcp-stage` (threshold 35 %). The *same* player element becomes `position:fixed`; the stage keeps its height so the page does not jump. Not while fullscreen, in PiP, during an ad, or after the viewer closed it (until the stage is visible again). Note: no ancestor may use `transform`, `filter` or `contain: layout/paint`, or `position:fixed` would be relative to it — the player removes the facade's `contain` on activation.
* **Theater.** The shell breaks out of the content column with `width: calc(100vw - scrollbar)`; the scrollbar width is measured so there is never a horizontal scrollbar.
* **White-label.** `controls=false`, `disableRemotePlayback`, `controlslist="nodownload noremoteplayback"`, WebKit media-control pseudo-elements hidden, `::cue` hidden (our overlay draws subtitles). The only branding is the site owner's logo.
* **Accessibility.** Buttons have labels and pressed/expanded state, the scrubber is a `role=slider` with `aria-valuetext`, the menu is keyboard-navigable (arrows, Home/End, Esc, ←), transcript lines are buttons, matches are announced, `prefers-reduced-motion` and `forced-colors` are respected.

### 4.4 Hooks

| Hook | Purpose |
|---|---|
| `vidcellar_player_config` filter `($conf, $video, $args)` | Change any per-player value (e.g. add ads, force sticky). |
| `vidcellar_player_tracks` filter `($tracks, $video)` | Supply subtitles/chapters/audio from elsewhere or sign their URLs. |
| `vidcellar_audio_access` filter `($allowed, $video_id, $video, $lang)` | Gate protected audio (Pro: buyers only). |
| `vidcellar_audio_token_ttl` filter `($ttl, $video_id)` | Lifetime of signed audio links (default 6 h). |
| JS `vidcellar:ready`, `vidcellar:theater`, `vidcellar:dock` (bubble from `.vcp-shell`) | Theme integration (e.g. hide a sticky header in theater mode). |
| JS `VidCellarPlayer.init(root)` / `window.vidCellarInit(root)` | Bind players added by AJAX or page builders. |

## Encoding pipeline (2.1.0)

`VidCellar_FFmpeg` (includes/class-vidcellar-ffmpeg.php) holds everything both encoders share: binary discovery, encoding settings (`vidcellar_encoding_settings`), hardware-encoder detection (cached in `vidcellar_hw_encoder_cache` for a day), single-pass rate-control arguments, and the detached job runner (`launch_detached()` / `check_process()`).

1. Upload → `VidCellar_Transcoder::schedule()` → `vidcellar_optimize_video` launches FFmpeg detached and returns. `vidcellar_optimize_video_tick` polls `uploads/vidcellar-private/videos/jobs/mp4-{id}/`. H.264/AAC sources within 8 Mbps are remuxed (`-c copy -movflags +faststart`); others are encoded. A failed copy/GPU attempt is retried once with libx264.
2. MP4 finished → `vidcellar_video_optimize_finished` → `VidCellar_ABR::schedule()` plans renditions (≤ source only) and queues `vidcellar_abr_tick`.
3. First attempt: one FFmpeg encodes every rendition (`-filter_complex split`), job files in `hls/{id}/_job/`. Renditions that did not finish are retried individually with libx264 (last attempt `-threads 1`).
4. Master playlist is written atomically from the renditions that succeeded.

Filters: `vidcellar_encoding_settings`, `vidcellar_ffmpeg_threads` (default 0 = all cores), `vidcellar_abr_allowed_resolutions`, `vidcellar_abr_ladder_definitions`, `vidcellar_mp4_allow_stream_copy`, `vidcellar_abr_max_concurrent_jobs`, `vidcellar_abr_nice`.

---

## Part 5 — Content protection (2.2.0)

### 5.1 Threat model and what each layer stops

| Threat | Layer | Where |
|---|---|---|
| Copying the video URL from the page / view-source | No stream URL in the HTML; the player asks for a session on click | `VidCellar_Player::render()`, `15-secure.js` |
| Sharing a playlist/segment link | Signed, short-lived tokens (default 10 min), refreshed in the background; optional /24-/64 network binding | `VidCellar_Security::issue_token()/verify_token()` |
| Hotlinking / embedding on another site | Origin → Referer allow-list, CORS only for allowed origins, `Cross-Origin-Resource-Policy: same-site`, edge rules | `check_origin()`, `send_cors_headers()`, `VidCellar_Server_Rules` |
| Download extensions grabbing `.m3u8` + segments | AES-128 encrypted segments; the key needs a valid token, an allowed origin and current access | `VidCellar_HLS_Crypto`, `/hls/key/{id}/{label}` |
| Saving the plain MP4 | "Encrypted stream only" refuses `?vc_stream` once an encrypted ladder exists | `mp4_blocked()` |
| Viewer whose membership ended keeps watching | Every token refresh and every key request re-runs the access check; a refusal swaps the video for the paywall card | `rest_session()`, `serve_key()`, `VCP.secure.lock()` |
| Screen recording | Not preventable on the web. A forensic watermark (identity + live time + session ID) makes recordings traceable; session log maps the ID back | `86-watermark.js`, `vidcellar_stream_sessions` |
| Reading private files directly | `.htaccess` deny (Apache 2.2/2.4) + nginx rule + self-test | `write_private_htaccess()`, `probe_private_folder()` |

This is strong access control, not studio DRM (Widevine/FairPlay/PlayReady). Those require a licensed CDM and a packager such as Shaka/Bento4 plus a DRM licence service; the session/key architecture here is the place to plug one in later (the key endpoint becomes a licence proxy).

### 5.2 Request flow

```
page HTML ── data-vcp-config.secure = {session, nonce}      (no URLs, no token)
   │ click
   ▼
POST /wp-json/vidcellar/v1/stream/session {video_id, native}
   ├─ check_origin()            Origin/Referer allow-list
   ├─ rate limit                per IP per minute
   ├─ authorize()               VidCellar_Access rules (video → category → default)
   │                            + vidcellar_hls_access (Pro purchases)
   ├─ 401/403 {code: vc_locked, paywall}  → player shows the paywall card
   └─ 200 {token, expires, refreshIn, hls, mp4, watermark, session}
          hls = /?vc_hls=12&vc_tk=TOKEN  (or /vcstream/12/master.m3u8?vc_tk=…)

master.m3u8    token → origin → rewrite variant URIs with the same token
720p/index     token → origin → MAP/segment URIs signed; EXT-X-KEY URI → key endpoint
key            token → origin → access re-check as the token's user → 16 bytes, no-store
segments       token (1 HMAC, no DB) → origin → file whitelist → PHP / X-Accel / X-Sendfile
```

hls.js gets `xhrSetup`, which replaces `vc_tk` in every request with the newest token, so a session survives any number of refreshes. Safari/iOS native HLS cannot rewrite URLs it already holds, so it gets one token covering the video (1.5 × duration + 10 min, ≤ 6 h) and recovers from an expired link by opening a new session at the same position.

### 5.3 Token format

```
{video}.{expires}.{user}.{bind}.{sig}
sig  = base64url(HMAC-SHA256(secret, "vc2|video|expires|user|bind")[0..16])
bind = "0" | first 10 hex of HMAC(secret, "net|" + IPv4 /24 or IPv6 /64)
```

`secret` is the `vidcellar_stream_secret` option (64 hex chars), separate from the WordPress salts: "Revoke all links" rotates it without logging anyone out. Pro clamps the lifetime to a rental's end through `vidcellar_access_expires`.

### 5.4 Encryption

* `videos.hls_key`: 256-bit random seed per video. Rendition key = `HMAC-SHA256(seed, "hls-key|720p")[0..16]`. Rebuilding HLS discards the seed (`vidcellar_abr_purged`).
* AES-128-CBC with PKCS#7 padding over the whole segment (`METHOD=AES-128`). IV = media sequence number (HLS default, no `IV=` attribute), so IVs never repeat within a rendition.
* `init.mp4` stays clear; `EXT-X-KEY` is written *after* `EXT-X-MAP`, which per RFC 8216 leaves the map unencrypted.
* New uploads: encrypted in `VidCellar_ABR::step()` before the master playlist is published (fail closed: an encryption error never publishes a clear ladder).
* Existing ladders: `VidCellar_HLS_Crypto::schedule()` → time-boxed, resumable steps write `hls/{id}/_enc/{label}/`; when every rendition is done the folders are swapped with `rename()` and `vidcellar_hls_encrypted` fires (Pro re-uploads offloaded segments).
* Verified: ffmpeg decodes all frames through the signed endpoints; WebCrypto in Chromium decrypts segments to valid `styp` boxes with the issued key and sequence IV.

### 5.5 Access rules

`VidCellar_Access` — modes `inherit | public | logged_in | restricted`. Restricted matches ANY selected role (incl. custom roles) or ANY active plan in WooCommerce Memberships (`wc_memberships_is_user_active_member`), MemberPress (`MeprUser::active_product_subscriptions`), Restrict Content Pro (3.x memberships, 2.x fallback) or Paid Memberships Pro (`pmpro_hasMembershipLevel`). Category rules act as playlist rules and move with a category rename.

Hooks: `vidcellar_access_decision`, `vidcellar_access_user_matches`, `vidcellar_membership_providers`, `vidcellar_paywall`.

### 5.6 Watermark

Canvas inside the player root (so it is inside fullscreen), `pointer-events:none`, random class, inline `!important` styles. Main block + independent faint "ghost" line; each jumps to a random position at a random interval (min–max seconds) and opacity, with a short fade (instant under `prefers-reduced-motion`). A MutationObserver and a 1.5 s computed-style check restore it if removed, hidden, shrunk, transformed or made transparent; after repeated tampering playback pauses. PiP is disabled for watermarked sessions, and iPhone's system fullscreen is replaced by a full-window player. Identity comes from the session response, never from cached HTML. Reusable outside the player: `VidCellarPlayer.Watermark.mount(container, opts, video)`.

### 5.7 Server rules

Generated with real paths under **Content Protection → Server rules** (`GET /wp-json/vidcellar/v1/stream/server-rules?server=nginx|apache` for administrators); examples in `docs/server-rules/`. Both were tested on nginx 1.24 + PHP-FPM and Apache 2.4 + mod_php: private folder 404/403, foreign Referer 403 at the edge, X-Accel-Redirect byte-identical with Range (206), and nginx `auth_request` → `/stream/validate` serving segments from disk (204 allow / 403 deny).

### 5.8 Hooks added in 2.2

| Hook | Purpose |
|---|---|
| `vidcellar_security_settings` filter | Override protection settings in code. |
| `vidcellar_stream_token_ttl`, `vidcellar_native_stream_token_ttl` | Token lifetimes. |
| `vidcellar_access_expires` filter `($ts, $videoId, $video, $userId)` | Cap token lifetime (Pro: rentals). |
| `vidcellar_allowed_stream_hosts` filter | Extra hosts for the Origin/Referer check. |
| `vidcellar_stream_session` filter | Change the session payload. |
| `vidcellar_watermark_enabled`, `vidcellar_watermark_payload` | Watermark on/off and content. |
| `vidcellar_hls_encrypt_budget` filter | Seconds per encryption step (default 15). |
| `vidcellar_hls_encrypted` action | A ladder was replaced by its encrypted version. |
| `vidcellar_category_renamed`, `vidcellar_category_deleted` actions | Category management. |

## Part 6 — Encoding progress (2.2.0)

"HLS: encoding 480p 0%" used to stay at 0% because the status was only computed on page load and could not be computed at all when the source had no container duration (typical of browser-recorded WebM). Now:

* `VidCellar_FFmpeg::progress_info()` reads only the tail of `-progress` output and understands `out_time_us`, `out_time_ms` and `out_time=HH:MM:SS`, plus `speed=`.
* `VidCellar_ABR::probe()` falls back to the stream duration and the Matroska `DURATION` tag; the duration is also written to the job folder at launch. With no `-progress` data, progress is estimated from the segments written so far.
* `admin-progress.js` polls `admin-ajax.php?action=vidcellar_progress` every 4 s (pauses in hidden tabs, backs off on errors) and swaps in a progress bar with %, encoded time, speed, ETA and renditions done. Each poll also nudges the job (throttled to once per 10 s per video), so encoding advances even when WP-Cron is idle. When a job finishes the row reloads to show the new actions.
