# Build status — initial handoff

Date: 2026-12-01

| Item | State |
|---|---|
| Architecture proposal | A2 historical design, conditional |
| Standalone Cloud Shell test | User reported receipt; not integrated |
| Stage 1A mock | Gemini reported partial pass; retry behavior issue discovered |
| Stage 1B mock | Gemini reported corrected behavior and basic locking pass |
| Repository audit by implementing agent | COMPLETE; see baseline and evidence below |
| OAuth account management | IMPLEMENTED with synthetic HTTP coverage; dedicated GOOGLE_CS_* settings are present in the protected AlphaLink backend environment; real consent and Google Console redirect setup remain unverified |
| Read-only Cloud Shell environment inspection | IMPLEMENTED with synthetic HTTP coverage; live API inspection not run |
| Controlled mock integration | BLOCKED pending an isolated, supported PMTA-to-controlled-sink handoff |
| CS core acceptance | NOT MET; interactive SSH diagnostics and real OAuth/app checks remain open |
| Live transport | BLOCKED / disabled pending separate gates |

## Implementing-agent baseline — 2026-12-01

- **Current AlphaLink deployment target:** `https://cipherglobal.fun` at `20.237.199.185`, confirmed by the root `.env` application URL and matching SSH target; this supersedes the former `baseheavy.shop` references in the historical Gemini notes. The OAuth/CS implementation and follow-up installer permission fix have both been deployed through the guarded installer.

- **Phase / status:** Phase 0 audit complete; safe Phase 1 account management and read-only portion of Phase 2 are implemented and under test. CS core acceptance is not met.
- **Repository:** Worked in `/media/akmed/4CF25768F25754F43/Alphalink`, the checkout containing this package and the referenced `.env` symlink. It is branch `codex/alphalink-fresh-install`, HEAD `d0903f17d837673e42a868213dfd6a016e8f6c1c`, remote `origin` points to the AlphaLink GitHub repository. A separate checkout was the initial shell directory and was not used for changes.
- **Pre-existing work preserved:** Before edits this checkout had 13 modified tracked files, five untracked paths (`AlphaLink_CS_Implementation/`, `apps/api/premium-audit.json`, `apps/api/qa-router.php`, `log_DMS/`, `scratch/`), and an existing deleted layout file. No pre-existing changes were staged or overwritten.
- **Architecture verified:** Global Tests currently dispatch through `AlphaLinkGlobalTestRunner` to the workspace PMTA SMTP listener, or `AlphaLinkGlobalTestNativeSender`; history is persisted only when sender output is returned. `WorkspaceGoogleProject` stores encrypted service-account JSON for Workspace Directory sync. No end-user Google OAuth or Cloud Shell account implementation exists. Existing builders, feedback parser, attempt model, SSH factory, and saved test-address model were inspected; no existing behavior was changed.
- **Local regression baseline:** `GlobalTestsWorkflowTest.php` passes **13 tests / 89 assertions** in the PHP 8.5.12 container. The focused Workspace/PMTA/install regression command passes **112 tests / 1,647 assertions and has 25 pre-existing failures** across Workspace Tool, campaign catalog, and PMTA page expectations. The container run is against the baseline checkout before feature edits. The host PHP 8.3.6 CLI cannot run PHPUnit because DOM and XMLWriter are missing; the PHP 8.5.12 container has the needed extensions.
- **Security/source findings:** Current Google Cloud docs require `https://www.googleapis.com/auth/cloud-platform` for Cloud Shell key registration; the published `addPublicKey` formats list RSA and ECDSA and do not list Ed25519. Cloud Shell documents a 50-hour weekly quota, non-interactive session termination after 40 minutes, a 12-hour cap, and 5 GB persistent `$HOME`. These are documentation checks only; no Google account, Cloud Shell environment, SSH host key, SMTP endpoint, or recipient was contacted.
- **Unresolved live prerequisites:** No end-to-end A2 run, user OAuth consent/client validation, trusted Cloud Shell SSH host-key identity, signed-message hash verification, synchronous PMTA accounting correlation, or supported-use confirmation is established. Live email transport remains disabled.
- **Actual source paths audited:** `apps/api/app/Models/{WorkspaceGoogleProject,WorkspaceGoogleAccount,WorkspaceCampaignTestAddress,CampaignTestMailAttempt,WorkspaceGlobalTestLog}.php`; `apps/api/app/Services/{Workspace/AlphaLinkWorkspaceDirectorySync.php,Campaigns/AlphaLinkGlobalTestRunner.php,Campaigns/AlphaLinkGlobalTestNativeSender.php,Campaigns/PmtaCampaignTestTransport.php,Campaigns/AlphaLinkGlobalTestReverseDnsResolver.php,PmtaSmtpConfigBuilder.php,PmtaVirtualMtaConfigBuilder.php,Analytics/AlphaLinkPmtaFeedbackCsvParser.php,Infrastructure/AlphaLinkInstallerSshSessionFactory.php}`; `apps/api/app/Http/Controllers/Web/WorkspaceGlobalTestController.php`; `apps/api/routes/web.php`; `apps/api/resources/views/console/global-tests/`; `apps/api/resources/views/console/tools/workspace/`; `apps/api/app/Services/Authorization/AccessRolePolicy.php`; `apps/api/tests/Feature/GlobalTestsWorkflowTest.php` and related Workspace/PMTA suites; feature matrix, parity report, blockers, evidence register, and recent Git history.
- **Current validation after implementation:** `CloudShellAccountManagementTest.php`: **13 tests / 101 assertions passed**. `GlobalTestsWorkflowTest.php`: **13 tests / 89 assertions passed**. Four focused Workspace service-account sync tests pass (**4 / 37**). The five-suite workspace/campaign/PMTA/SSH regression command returned **112 passed / 25 pre-existing failures / 1,647 assertions**, identical to the recorded baseline. Targeted Pint passed. All HTTP calls in new tests use synthetic responses.
- **Files changed for this slice:** account/event models and migration; account controller/service and sanitized provider exception; account-management Blade view and Global Tests navigation/link; Cloud Shell config and `.env.example`; Global Test CS dispatch guard and selectable locked option; focused feature tests. No Workspace service-account model/service or live PMTA configuration was changed.
- **OAuth / API boundary:** The protected root `.env` contains `GOOGLE_CS_CLIENT_ID`, `GOOGLE_CS_CLIENT_SECRET`, `GOOGLE_CS_PROJECT_ID`, and `GOOGLE_CS_REDIRECT_URI`; only key names and presence were inspected, and no values were emitted. The redirect URI is exactly `https://cipherglobal.fun/auth/google/cloudshell/callback`. Application config maps only these dedicated CS keys; `GOOGLE_CS_ENABLED` defaults false. No Google Console settings, real consent, or Cloud Shell API request were verified. Account operations require explicit enablement, client settings, and a secure app URL. The environment read stores only an allowlisted documented state and observation time; it discards SSH host/port/user, public keys, web host, and raw provider bodies.
- **Remaining blockers:** No verified interactive SSH host identity or supported-key bootstrap; no supported-use confirmation for final-hop SMTP; no controlled PMTA sink/correlation or cryptographic DKIM verification; no real OAuth/Cloud Shell app run; no visual light/dark/responsive browser review. Live transport remains locked and crafted CS requests return HTTP 422 before the PMTA sender.
- **Next phase:** Do not add SSH or message handoff until the missing OAuth client, verified host identity/key lifecycle, isolated receiver, and supported-use gates are supplied. Continue with documented safe account/inspection functionality only; do not mark `CS_CORE_IMPLEMENTED` or `CS_MOCK_TRANSPORT_VERIFIED` yet.

## Current AlphaLink server target verification — 2026-12-01

- The root `.env` identifies `https://cipherglobal.fun` and `20.237.199.185`; DNS for the app host resolves to the configured SSH address. A pinned SSH host key was present, and the read-only check used strict host-key verification.
- The host serves `/var/www/alphalink/current` from release `9b70ab8`; `/var/www/alphalink/source` is the clean `injo007/AlphaLink` checkout on the `master` branch, with the installer branch pin also set to `master`.
- The server-local HTTPS `/up` check returned **200**. A public request to `https://cipherglobal.fun/up` returned **403** from this client, so public health is not confirmed by that probe.
- This was a read-only identity check. The CS slice had not yet been deployed at this checkpoint.

## OAuth callback implementation and validation — 2026-12-01

- **Callback:** Laravel now registers `GET /auth/google/cloudshell/callback` as `google.cloudshell.callback`, protected by web session, authenticated/active-user middleware, session authentication, and a 20/minute throttle. OAuth session state is single-use and binds the initiating user, workspace, optional account for reauthorization, PKCE verifier, and configured redirect URI.
- **Environment:** `config/cloud-shell.php` reads only `GOOGLE_CS_ENABLED`, `GOOGLE_CS_CLIENT_ID`, `GOOGLE_CS_CLIENT_SECRET`, and `GOOGLE_CS_REDIRECT_URI`. Blank redirect uses configured `APP_URL` plus the named callback route; an explicit URI must match that app origin and callback path. Root `.env` has the exact requested callback and CS-specific client keys; no credential values are stored in Git or this report. Workspace service-account integration is unchanged. Live SMTP remains hard-disabled.
- **Validation:** `CloudShellAccountManagementTest.php` passes **13 tests / 101 assertions**; `GlobalTestsWorkflowTest.php` passes **14 / 96** after the selectable CS option and server guard regression; focused Workspace service-account sync tests pass **4 / 37**. `route:list --path=auth/google/cloudshell --json` shows the exact route and auth/session/throttle middleware. PHP lint, targeted Pint, JavaScript syntax check, and `git diff --check` pass.
- **Regression boundary:** The complete `AlphaLinkWorkspaceToolTest.php` reports four failures in both the clean task checkout and the existing F41 checkout: one legacy table-heading assertion and three workspace-project permission expectations. This establishes they are present in the pre-feature checkout; the focused Google service-account sync tests pass. No feature claim relies on those failures.
- **Still unverified:** Google Cloud Console redirect registration, real user consent/callback, authenticated AlphaLink UI response, and actual Cloud Shell API access. This OAuth/account slice remains TESTING. No SSH, Cloud Shell start/key registration, PMTA handoff, or message delivery was attempted.

## Global Tests CS sending option — E-CS-01 follow-up — 2026-12-01

- **UI:** `Global Tests` now shows CS as a selectable option beside IP, VMTA, and SMTP. The Domain selector remains a separate field. The menu displays all four options; selecting CS clears PMTA route choices and shows an explicit lock notice.
- **Transport gate:** The send button becomes disabled for CS, and the browser submit handler stops without a request. The controller independently returns HTTP 422 for forged `cloud_shell`/CS requests before invoking either sender; the test confirms no history row is created. `live_transport_enabled` remains hard-coded false.
- **Validation:** `GlobalTestsWorkflowTest.php` passes **14 tests / 96 assertions**, including rendered selectable option and forged-request rejection. `CloudShellAccountManagementTest.php` passes **13 / 101** and four focused Workspace service-account sync tests pass **4 / 37**. PHP lint and Pint pass; Node `--check` passes for `global-tests.js`; `git diff --check` passes.
- **Still unverified:** The production authenticated browser view, actual Google consent/API use, and every live CS delivery capability. This option is discoverable/selectable only; it does not send.

## AlphaLink production OAuth configuration check — 2026-12-01

- **Deployment:** Commits `ce418dca637a17a76ec475397dbc30c30dd2d28f` and `6418c94cc04b53a1c687939accf6e7829b309443` were pushed to GitHub `master` and the guarded installer deployed `6418c94cc04b53a1c687939accf6e7829b309443` to the confirmed `cipherglobal.fun` server. The account-table migration completed; the installer’s server-local HTTPS health check passed.
- **Environment:** Dedicated Cloud Shell settings were copied from the protected local environment into `/etc/alphalink/.env` through an atomic write. The file remains `root:www-data` mode `0640`; values are omitted from this report. Laravel runtime reports OAuth enabled, the app host and configured callback host both `cipherglobal.fun`, callback path `/auth/google/cloudshell/callback`, and `live_transport_enabled=false`.
- **Route and health:** The deployed Laravel route list confirms the named callback, GET method, and web/auth/active-user/session-authentication/20-per-minute middleware. PHP-FPM, Horizon, suppression, and scheduler services are active; server-local HTTPS `/up` returns **200**.
- **Secret-cache correction:** The first runtime check found Laravel's cached config file at mode `0644`; it was immediately restricted. The follow-up deployment ran the bootstrap-cache permission normalizer after active config builds. The final config cache is `www-data:www-data` mode `0660`; only the PHP-FPM service account and its group can read it. Installer contract assertions cover config-cache and optimize call sites; two focused installer tests pass **2 / 11**.
- **Still unverified:** Google Console redirect registration, real user consent/callback, actual Cloud Shell API access, and the authenticated production account page. The user-facing Cloud Shell send mode remains selectable but locked; no SSH diagnostics or message delivery ran.

## Campaign routing menu CS visibility — E-CS-02 — 2026-12-01

- **User evidence:** The supplied Campaign Create screenshot showed IP, VMTA, SMTP, and DOMAIN but no CS entry.
- **Implementation:** Campaign Create now renders `CS (Global Tests only)` as a visible disabled option alongside the four existing choices, with the picker showing all five choices. A nearby link opens Global Tests. The campaign revision routing control also displays the disabled option and link. Campaign and scheduled sending cannot use CS; operator initiated CS remains in Global Tests and sending stays locked there.
- **Validation:** The focused Campaign Create test passes (**1 test / 6 assertions**, no warnings), and the full `GlobalTestsWorkflowTest` has no failures (**14 tests / 96 assertions**, no warnings). Targeted Pint and Blade compilation pass. The broad historical Campaign Create test still fails its pre-existing assertion about the offer suppression-file message; it is not counted as passed. `git diff --check` passes. Commit `057f25227bd7b4bdd4119dc8ba68bdc62793f788` was pushed to GitHub `master` and deployed as the active release on `cipherglobal.fun`; the guarded installer found no migrations pending, verified PostgreSQL backup `/var/backups/alphalink/deploy-057f25227bd7b4bdd4119dc8ba68bdc62793f788-20261201T174533Z.dump`, confirmed PHP-FPM/Horizon/suppression/scheduler active and server-local HTTPS `/up` returned 200. The active Campaign Create Blade SHA-256 `ac8c56318597f434b4f0988404351f504e90da8fe5ec0d1d754c6653313e6361` matches local source.
- **Still unverified:** The authenticated application UI through the user’s proxy was not available for a live visual check. Google consent/API use, Cloud Shell SSH diagnostics, controlled SMTP handoff, and delivery remain unverified; live transport remains locked.

## Agent update template
- Phase / status:
- Actual source paths inspected:
- Files changed:
- Test evidence (sanitized):
- Regressions checked:
- Remaining blockers:
- Rollback / cleanup:
- Next authorized phase:


## One-recipient CS test cap — E-CS-03 — 2026-12-01

- **User direction:** CS should appear across sending-option surfaces and be used for very small sends. The cap is set to one recipient per CS test submission. This scope update does not unlock campaign, scheduled, or bulk dispatch.
- **Implementation:** `config/cloud-shell.php` sets `max_test_recipients=1`. Global Tests shows the cap beside CS, checks it in the browser, and enforces it again in `WorkspaceGlobalTestController` before the hard live-transport rejection. Campaign Create, campaign revision, Drop, and Warmup routing controls all display CS with the same cap notice; it stays disabled in Campaign, Drop, and Warmup. Those backend validators continue rejecting CS before draft persistence or queuing. Existing IP, VMTA, SMTP, and DOMAIN behavior is unchanged. `live_transport_enabled` remains false.
- **Validation:** `GlobalTestsWorkflowTest.php` passes **15 tests / 103 assertions**, including one recipient remaining blocked, two recipients rejected before the transport lock, no sender invocation, and no history persistence. Focused Campaign Create and revision view tests pass **1 / 6** and **1 / 15 assertions**. The focused Drop/Warmup route-render test passes **1 / 8**, Drop CS rejection passes **1 / 4**, and Warmup forged-route plus normal create/send regression passes **1 / 26**. Tests use synthetic workspace fixtures; no live transport or message delivery was attempted.
- **Still open:** CS end-to-end handoff, authorized interactive diagnostics, verified recipient policy, mock transport, Google OAuth consent/API, authenticated production UI, and supported-use/live transport validation. CS remains visible and locked; do not mark core or transport gates complete. No deployment has been made for this slice yet.
