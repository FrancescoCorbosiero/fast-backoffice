# Pipeline

How a client's change request becomes a change on their website (design.md §4.2 **Pipeline**, §5.6). The module is layer 5: it uses Websites and Repositories, Contacts, Scheduling and Audit, and nothing uses it.

## 1. Flow

```
client (portal) or owner (panel)
   │ SubmitChangeRequest
   ▼
received → queued ──RunStaticSiteRequest──▶ running ──▶ preview_ready ──▶ approved ──DeployStaticSiteRequest──▶ deployed
             ▲                                 │ │            │  Approva / Rifiuta           │
             │ AnswerChangeRequest             │ └▶ failed    └▶ rejected ──CleanupRequest   └▶ failed
             └──────────── needs_input ◀───────┘
```

1. **Submit.** The request is recorded with snapshots of the client's and the website's names, gets the branch `req/<id>` and a random preview slug, and the job is dispatched after the row is committed. The website must have a pipeline in status `ready`. It may carry photos, stripped of their metadata and stored before the row (§10).
2. **Run** (`RunStaticSiteRequest` → `Actions\RunChangeRequest`, on the worker). The runner prepares the checkout, reads `pipeline.yml` and `CLAUDE.md` from `origin/<default branch>` (never from the request branch), and runs the Claude Code CLI headless on the branch with the change prompt (§6), the request's photos waiting in an untracked `pipeline-uploads/` folder (§10); the repository's `.git/config` is put back as it was afterwards and the folder removed. Then the **path gate** (§7) checks what the run touched; the manifest's `build` runs; the output folder is copied to the preview root under the slug; the branch is pushed; the request becomes `preview_ready`. No commits, a refused path, a failed build or a CLI error end the request as `failed`: `error` holds the raw reason for the owner, `client_error` a sentence for the client (the agent's own explanation when it changed nothing; nothing technical otherwise).
2b. **Ask.** A run that leaves no commits but says why does not fail: the request goes to `needs_input`, its answer stored as the agent's turn of the request's `conversation`. The prompt (§6) lets the agent end that answer with a `<domande>` block, JSON questions with suggested options (`Support\AgentQuestions` reads it defensively: at most 4 questions of 5 options, anything malformed dropped, the text kept). The portal shows the text and the questions as choices with a free-text box; `AnswerChangeRequest` turns the options picked (only among those offered) and the text into the client's turn and queues the same request again, photos and branch included. The next run's prompt carries the exchange inside the `<richiesta>` block, untrusted like the request. A run with no commits and no answer still fails. A request left in `needs_input` keeps its photos: retention counts from the end of a request (§10).
3. **Decide.** The owner in Asset › Richieste di modifica, or the client in the portal, approves or rejects. Both only change the state (and record who decided in the audit trail); the worker does the rest.
4. **Deploy** (`DeployStaticSiteRequest` → `Actions\DeployChangeRequest`). The request is claimed (`deploy_started_at`, one UPDATE), the branch is fetched and gated again and fast-forwarded onto the default branch locally. When the manifest has a `deploy` command, the site is built on the merged tree first; then the default branch is pushed and the command runs (it gets the git credentials, the build never does). Without a `deploy` command the push is the deploy (deploy-on-push hosts). The remote branch and the preview folder are removed. A non-fast-forward merge or a failed build fails the request without pushing anything; a failed deploy command leaves the branch merged and pushed, and says so.
5. **Reject** → `CleanupRequest` removes the remote branch and the preview.

**Onboarding** is the same machinery with `kind = onboarding`: linking a repository to a website (Asset › Pipeline siti) creates an onboarding request on `pipeline/onboarding`. The CLI audits the repository and writes exactly `pipeline.yml` and `CLAUDE.md` (§4); both are shown on the request for the owner to read. Approving runs `MergeOnboarding`: fast-forward onto the default branch, push, and the website's pipeline becomes `ready`. Rejecting leaves it `none`.

A repository that already has a valid `pipeline.yml` on its default branch (onboarded before, or written by hand) usually gets a run with no commits. That is not a failure: when `ManifestReader` accepts `pipeline.yml` from `origin/<default>`, the request shows it (and `CLAUDE.md`, when there is one) as the generated files and goes to `preview_ready`, with no branch pushed. On approval `MergeOnboarding` sees that the onboarding branch has nothing beyond the default branch (it isn't on the remote, or has no commits of its own), still runs the path gate and reads the manifest, skips the fast-forward and the push, and only makes the pipeline `ready` (`deployed`, `PipelineReady`). A run with no commits and no valid `pipeline.yml` on the default branch fails as before, with the agent's explanation (and the manifest's error, when there is an invalid one).

Every transition writes an audit entry (`pipeline.change_request.<status>`) and dispatches an event (`Events\`). The owner's notification channel is the dashboard: **Anteprime da approvare**, **In pubblicazione**, **Fallite negli ultimi 30 giorni**.

## 2. Configuration (`config/pipeline.php`)

**The switch.** The whole department is off unless `PIPELINE_ENABLED=true`. Off:

- the panel has no Richieste di modifica, no Pipeline siti, no dashboard counters, and no pipeline section on the contact and website pages;
- the client portal's routes don't exist (`/area-clienti/…` answers 404), so nobody can sign in, ask or approve;
- `pipeline.deploy-approved` and `pipeline.prune-attachments` are not registered, so Attività programmate doesn't list them and `scheduling:run` refuses them. Photos are therefore kept past their 90 days while it's off;
- `pipeline-worker` is behind the Compose profile `pipeline`: `bin/prod up` and `bin/prod deploy` don't start it and stop it when it runs (not in the middle of a request: they say so, and the next `bin/prod up` stops it).

Nothing is deleted: tables, requests, photos, checkouts and jobs still in the queue stay, and a merged contact is still followed. The migrations, the month's report and the audit trail keep working. A job left in the queue runs when the pipeline is turned on again, so look at the requests "In coda" and "Approvata" before doing it. The pipeline receives no webhook, so there is nothing to turn off on GitHub or elsewhere; a deploy key on the clients' repositories stays valid until it's removed there.

Turning it on or off: change `PIPELINE_ENABLED` in `.env.production`, then `bin/prod deploy --no-pull` (a plain `up` would start the worker from an image built before it was turned off). `bin/prod status` says which it is.

| Key | Env | Meaning |
|---|---|---|
| `enabled` | `PIPELINE_ENABLED` | The switch above (default `false`; `true` in tests) |
| `workspace_root` | `PIPELINE_WORKSPACE_ROOT` | Checkouts, one folder per website id (default `storage/app/pipeline`) |
| `preview_root` | `PIPELINE_PREVIEW_ROOT` | Built previews, one folder per request slug (default `storage/app/previews`) |
| `preview_domain` | `PIPELINE_PREVIEW_DOMAIN` | Previews are served at `https://<slug>.<domain>` (§5) |
| `claude_binary` | `PIPELINE_CLAUDE_BINARY` | The CLI (`claude`) |
| `claude_model` | `PIPELINE_CLAUDE_MODEL` | Empty = the CLI's default; a Sonnet-class model is enough for static sites |
| `anthropic_api_key` | `ANTHROPIC_API_KEY` | Passed to the CLI process only |
| `max_cost_usd` | `PIPELINE_MAX_COST_USD` | `--max-budget-usd` per run |
| `timeout_seconds` | `PIPELINE_TIMEOUT_SECONDS` | The CLI run |
| `build_timeout_seconds` | `PIPELINE_BUILD_TIMEOUT_SECONDS` | The manifest's build and deploy commands |
| `git.name`, `git.email` | `PIPELINE_GIT_NAME`, `PIPELINE_GIT_EMAIL` | The committer on pipeline branches |
| `git.env` | `PIPELINE_GIT_SSH_COMMAND`, `SSH_AUTH_SOCK` | Passed only to git calls that reach origin |
| `queue.connection`, `queue.name` | `PIPELINE_QUEUE_CONNECTION`, `PIPELINE_QUEUE` | `redis-pipeline` / `pipeline`; `sync` in tests |
| `portal.link_minutes` | `PIPELINE_PORTAL_LINK_MINUTES` | Validity of a sign-in link |
| `portal.mailer` | `PIPELINE_PORTAL_MAILER` | Empty = the default mailer |
| `attachments.max_files`, `max_mb`, `max_total_mb`, `max_megapixels` | | A request's photos (§10): 10, 25 MB each, 90 MB in all, 50 megapixels |
| `attachments.mimes` | | JPEG, PNG, WebP: it can only narrow what the sanitizer handles |
| `attachments.keep_days` | | Days after a request ends before its photos' files go (90) |
| `attachments.disk` | `PIPELINE_UPLOADS_ROOT` | The private disk `pipeline-uploads` (`config/filesystems.php`), rooted at `storage/app/pipeline-uploads`: the `pipeline_uploads` volume in production |

The jobs run on their own connection (`redis-pipeline` in `config/queue.php`, `retry_after` 4000 s) so a long run is never handed to a second worker. **Only the `pipeline-worker` container consumes it** (§3): Horizon does not, so these jobs are not on the `/horizon` dashboard. One exception ends a job (`maxExceptions` 1: a crashed run is never silently re-run); a job that finds the website's checkout held by another job goes back to the queue and tries again a minute later, up to `tries` times (30, about half an hour of waiting), after which the request is marked failed. The job class sets these, so the worker's own `--tries` flag does not apply. A request's status checks and the deploy claim make a second dispatch of the same request harmless. A failed run is on the request itself (`failed` + `error`) and in `php artisan queue:failed`.

## 3. The worker

The runner (`Support\PipelineRunner`) and everything that touches git, the CLI or a build only ever run inside queued jobs on the `pipeline` queue. Web containers run no git. The worker container (`docker/prod/Dockerfile`, target `worker`; `docker-compose.prod.yml`, service `pipeline-worker`) needs:

- `git`, `openssh-client`, `bash`, Node.js and `@anthropic-ai/claude-code` (the `claude` binary), and whatever the sites' builds need (Node for npm builds; add Hugo or others to the image as sites require them);
- a writable `HOME` (the CLI writes under `~/.claude`);
- the volumes `pipeline-workspace` (checkouts), `previews` (served by the preview vhost, §5) and `pipeline_uploads`, read-only (the requests' photos, §10);
- in its environment only: the database and Redis settings, `APP_KEY`, `ANTHROPIC_API_KEY`, and git credentials: a deploy key mounted read-only and named by `PIPELINE_GIT_SSH_COMMAND` (`ssh -i /run/secrets/pipeline_deploy_key -o IdentitiesOnly=yes`), or an SSH agent socket. No PEC, SES or S3 secrets.

Every process the runner starts gets an **allowlisted environment** (`Integrations\SymfonyCommandRunner`): PATH, HOME, locale, plus exactly what the call needs (the committer identity and `core.hooksPath=/dev/null` for git; the API key and `SHELL=/bin/bash` for the CLI, whose Bash tool fails with "No suitable shell found" without one (the image is Alpine, which has no bash of its own); builds get no `SHELL`; credentials only for `clone`, `fetch` and `push`). The build and deploy commands inherit none of the app's variables. That is the boundary, and its limit: they run repository code as the worker's own user, in the worker's container, so a hostile build could still read what that user can read (the mounted deploy key, the worker's own `/proc` environment). Keep the worker's environment to what §3 lists, never the PEC, SES or S3 secrets, and treat a client's repository as code you run. The image holds none either: `.dockerignore` keeps `.env*` out of the build, because the app image copies the whole context, and with `APP_ENV=production` Laravel would load a `.env.production` found there (`ProductionSafetyTest`). Running the build and the CLI as a second, unprivileged user (or in a sidecar without the key) is the next hardening step; it is not in this phase.

The CLI runs with `--bare` (no repository hooks, settings, memory or CLAUDE.md auto-discovery: the approved `CLAUDE.md` from the default branch is passed with `--append-system-prompt-file`), `--strict-mcp-config`, `--disable-slash-commands`, `--no-session-persistence`, `--setting-sources user`, `--permission-mode acceptEdits`, the file tools plus `git add/commit/status/diff/log/mv` only (`git mv` places a photo, §10), no web tools, `--max-budget-usd` and `--output-format json`. The prompt is one argv element: nothing a client wrote is ever part of a shell string.

Recovery: `php artisan scheduling:run pipeline.deploy-approved` (hourly on the scheduler) re-dispatches approved requests whose deploy never started or whose worker died; the deploy claim makes a double dispatch harmless.

## 4. `pipeline.yml`

Written by the onboarding run at the repository root, read from the default branch, approved by the owner:

```yaml
build: "npm ci && npm run build"   # from a clean checkout; installs what it needs
output_dir: dist                   # relative to the root, inside the repository
editable_paths:                    # files or folders a change request may touch
  - content
  - layouts/partials
deploy: "./deploy.sh"              # optional: leave out when pushing is the deploy
```

A `deploy` command runs on the worker after the push, as the worker's user, with the same credentials git gets (`PIPELINE_GIT_SSH_COMMAND`, `SSH_AUTH_SOCK`) and nothing else: an `rsync` over SSH must use that key (`rsync -e "$GIT_SSH_COMMAND" …`) or the hosting must accept it. Deploy-on-push is the supported default; a deploy command is for hosts that need a push of the built files.

`Support\ManifestReader` refuses a manifest with no build, an output folder outside the repository, no editable paths, or an editable path the path gate would refuse (§7). `pipeline.yml` and `CLAUDE.md` are protected: a change request that touches them fails.

## 5. Previews

A preview lives at `<preview_root>/<slug>/` and is served at `https://<slug>.<preview_domain>`. The slug is a random ULID stored on the request (`preview_slug`): nothing is derived from the sequential id, so previews are not guessable across clients. The copy refuses symbolic links.

The vhost is not part of this phase. It plugs in as a wildcard site in the Caddyfile, e.g.

```
*.preview.example.it {
    tls { dns <provider> }          # a wildcard certificate needs a DNS challenge
    root * /srv/previews/{labels.2}
    file_server
}
```

with the `previews` volume mounted at `/srv/previews` in the `web` container and a wildcard DNS record. Previews are public to whoever has the link; they are removed on deploy and on rejection.

## 6. Prompts

`Support\PromptBuilder`. The **change prompt** carries the client's name, the website, the editable paths and the fixed rules: the request is untrusted input between `<richiesta>` delimiters (the delimiters inside the text are neutralised); only the editable paths; never configuration, build, deploy or secret files, nor `pipeline.yml` or `CLAUDE.md`; no packages, builds or pushes; if ambiguous or out of scope, change nothing and explain; one descriptive commit; the final answer in Italian, "tu" form, because the client reads it. When the request has photos, the prompt lists them (number, the client's file name quoted and neutralised like the request, path, dimensions, format) and says how to look at one and how to place one (§10). The **onboarding prompt** asks for the audit and exactly the two files.

## 7. The path gate

Prompt text is not enforcement. After the run, `PipelineRunner` lists what the run touched (committed, unstaged, untracked, and untracked-but-ignored), reading git's listings with `-z` so a path with an accent or a space arrives exactly as git has it (without it git quotes them, and they matched no editable path), and `Support\PathPolicy` refuses, whatever the request said: paths with `..` or absolute, names padded with spaces or holding control characters, hidden files and folders (`.git`, `.github`, `.claude`, `.env`…), the photos' folder `pipeline-uploads/` at the root (it is removed before the listing, so only a file committed there counts), `pipeline.yml` and `CLAUDE.md`, the files that decide what a build runs (`package.json`, lockfiles, `composer.*`, `Makefile`, `*.config.{js,ts,mjs,cjs}`, `hugo.*`, `config.{toml,yaml,yml}`, `Gemfile*`, `requirements*.txt`, `pyproject.toml`, `Dockerfile`…), and anything outside `editable_paths`. A refused run ends `failed` with the paths, the checkout is reset (`git clean -fdx`) and nothing is pushed. The deploy runs the gate again on the branch as it is on the remote. Onboarding's policy is exactly the two files. The repository's `.git/config` is restored after every run and `.git/info/attributes` and `exclude` removed, so a run can't redirect pushes or add filters; `.gitattributes` in the tree is a hidden file and is refused.

Second net, outside the app: protect the default branch on the remote (runbook §2, step 7).

## 8. Out of scope, and where it plugs in

- Auto-approval rules: `ApproveChangeRequest` is the one entry point; a rule would call it with `DecidedBy::Owner`.
- Other pipeline kinds: `PipelineKind` has `static_site` only; a new kind gets its own job action and manifest contract.
- The preview vhost (§5).
- A deploy path in Websites: there is none; the manifest's `deploy`, or the push, is the deploy.
- Client profiling data: it will feed `PromptBuilder` as **context**, read through the owning module's public Queries, never as a source of permissions. What a run may touch is decided by the manifest and the path gate only.

## 9. Tests

`tests/Feature/Pipeline`: every transition and refused transition (`ChangeRequestsTest`), the policy and the portal guard (`PolicyTest`), the run, the gate, the build, the preview, the photos' folder and the environment allowlist (`RunStaticSiteRequestTest`), the photos' limits, storage, routes, copies and retention (`AttachmentsTest`), onboarding and its merge (`OnboardingTest`), deploy, claim, recovery and cleanup (`DeployTest`), the panel (`PipelinePagesTest`), the portal (`PortalTest`); `tests/Unit/Pipeline` for `PathPolicy`, `ManifestReader` and the image sanitizer (`ImageSanitizerTest`, on images built in code by `tests/Support/ImageFixtures`: no binary fixture, no real photo, invented GPS, a canary string in every metadata block). Git, the CLI and the build are faked behind `Integrations\CommandRunner` (`tests/Support/FakeCommandRunner`), which records every argv and prints path listings the way git does (NUL-terminated with `-z`, quoted without). The real CLI was not run where this phase was written.

## 10. Attachments

A change request can carry photos: "metti questa foto nella pagina Chi sono", "nuova opera: ecco la foto". The client attaches them in the portal's form (a plain `<input type="file" multiple>`, no JavaScript; iOS hands over JPEG), the owner on the panel's create page; "Ripeti richiesta" copies the ones still kept to the new request, for the same client and website only.

**Limits** (`pipeline.attachments`): JPEG, PNG and WebP; 10 per request; 25 MB each; 90 MB in all, because the portal sends every photo in one POST and Cloudflare refuses bodies over 100 MB; 50 megapixels, read from the header, since the site's build decodes every image. PHP (`docker/prod/php.ini`: 25M per file, 100M per POST) and Livewire's temporary uploads (`config/livewire.php`: 25 MB) let that through, and `ProductionSafetyTest` keeps them in step. The type is read from the bytes (`Support\Images\ImageSignature`), never from the name or what the browser claims; AVIF and HEIC are recognised only to tell the client to export a JPEG. Every problem comes back at once, in Italian: the client has to choose the photos again after any error.

**Metadata** (`Support\Images`): stripped at the byte level before anything is stored. No pixel is ever decoded or re-encoded.

- JPEG: the tables, the frame and the scans are copied byte for byte (baseline, extended or progressive Huffman at 8 bits, what browsers show; anything else is refused). Kept, rebuilt to their fixed size: JFIF without its thumbnail, the ICC profile, Adobe's colour transform. Dropped: EXIF (GPS, camera, dates, its thumbnail), XMP, IPTC, every other APPn (MPF, JUMBF/C2PA), comments, metadata between the scans of a progressive file, and everything after the image's end (MPF secondary images, gain maps, trailers, each with its own EXIF).
- PNG: an allowlist of chunks (the image, its palette and transparency; gAMA, cHRM, sRGB, iCCP, sBIT, cICP, mDCV, cLLI; bKGD, pHYs, sPLT, hIST; APNG's acTL, fcTL, fdAT), checksums checked. eXIf, text chunks (XMP, "Raw profile" EXIF), tIME, previews and private chunks are dropped, an unknown critical chunk is refused, and anything after IEND is cut: that is where a cropping tool may have left the uncropped original.
- WebP: the simple formats have no room for metadata. The extended one keeps VP8X, ICCP, ANIM, ANMF, ALPH, VP8 and VP8L, also inside each animation frame, and drops EXIF, XMP, unknown chunks and anything past the RIFF length.
- Orientation: when the EXIF said 2 to 8, the clean file carries the smallest EXIF that keeps it, a TIFF with IFD0 holding the one entry Orientation (JPEG: one APP1; PNG: an `eXIf` before the first IDAT; WebP: an EXIF chunk after the image data, and its VP8X flag). Browsers and sharp honour it. 1, or none, leaves no EXIF at all. The dimensions stored are as displayed.
- Two nets behind the format code: the result must come out of a second pass unchanged, and a scan of its bytes must find no EXIF, TIFF, XMP or Photoshop marker but the orientation block; otherwise the upload is refused.
- What a lossless strip can't remove: quantisation tables still hint at the camera or software. Gain maps (Ultra HDR, Apple's) and an Adobe RGB signalled only in EXIF go with the rest.

**Storage**: the private disk `pipeline-uploads` (`config/filesystems.php`), never under `public/`, never served by URL. In production it is the `pipeline_uploads` volume, shared by `app` (writes on upload, serves the authorised routes), `scheduler` (retention) and `pipeline-worker` (reads, mounted read-only: it runs client code), and mirrored nightly by `backup` (runbook §4). Not the Files module: S3 would put credentials in the worker (§3). Stored names are generated (a ULID and the extension of the real type, `Support\AttachmentStore`); the client's file name is for display only, cleaned (valid UTF-8, no path, no control or formatting characters), and never part of a path or a header. The files are written before the rows and deleted if the transaction fails; after a successful submit from the panel, Livewire's temporary originals are deleted at once.

**Viewing**: only through `GET /area-clienti/richieste/{id}/foto/{attachment}` (the portal guard) and `GET /admin/change-requests/{record}/attachments/{attachment}` (the panel's login), both authorised by `ChangeRequestPolicy::view` (`Http\AttachmentsController`). A denial, an attachment of another request and a removed file are all a 404, as for the request itself. The responses are inline, typed by the real format, `nosniff`, `Content-Security-Policy: default-src 'none'; sandbox`, `Cache-Control: private`. The request pages show the photos as lazy thumbnails; the portal's sit in a closed `<details>`, so mobile data isn't spent until it's opened.

**The run**: before the CLI starts, the runner (`Support\WorkspaceUploads`) creates `pipeline-uploads/` at the checkout root (a repository that already has anything of that name, a link included, can't take photos: the run fails and the entry is left alone), copies the photos still kept, in position order, as `1-<slug>.<ext>`, `2-…` (the slug of the client's file name), each checked against its sha256 while it streams, and writes `/pipeline-uploads/` into `.git/info/exclude`, so `git add -A` can't sweep them in. The prompt lists them, says the agent sees one by opening it with Read, and how to place one:

```
git add -f pipeline-uploads/<file> && git mv pipeline-uploads/<file> <destination>
```

The destination is under the editable paths, following the site's `CLAUDE.md` (an artwork's folder, a page's images), with a short descriptive ASCII name, not the upload's own (it may carry a date or a place). `git mv` creates no folders: a new folder is made by writing the file that belongs in it first, never a placeholder. The images are used as they are; the site's build optimises them. `Bash(git mv:*)` is the one tool added. After the CLI, in the same `finally` that restores `.git/config`, the folder is removed without following links, before the gate: unused photos and leftovers are not a violation, and the agent's final answer says which photos it used and why not the others. A file committed under `pipeline-uploads/` stays one: the gate always refuses that folder, on the run and on the deploy. Onboarding gets no photos. If a worker dies mid-run, the folder stays in the checkout until the next run's `prepare()` cleans it.

**Retention**: `pipeline.prune-attachments` (daily, 03:40) deletes the files of requests deployed, rejected or failed more than `keep_days` (90) ago, counted from `finished_at`, which `moveTo()` stamps when a request ends (`updated_at` moves when contacts are merged). The rows stay, marked `removed_at`, with one audit entry per request (`pipeline.change_request.attachments_removed`). The same pass deletes a removed photo that came back (a restore) and, after a day, a file no row knows (an upload that died before its row was written). Unlinking a pipeline deletes nothing.

**To verify on a real run** (the CLI was not run where this was written): Read on a photo over the API's limits (5 MB, 8000 px a side), which depends on the CLI shrinking it; if it doesn't, the follow-up is viewing copies outside the checkout, passed with `--add-dir`. `git mv` into a folder the agent made by writing a file. Repositories that keep images in Git LFS are not supported: the worker has no git-lfs.
