# Build status — initial handoff

Date: 2026-12-01

| Item | State |
|---|---|
| Architecture proposal | A2 historical design, conditional |
| Standalone Cloud Shell test | User reported receipt; not integrated |
| Stage 1A mock | Gemini reported partial pass; retry behavior issue discovered |
| Stage 1B mock | Gemini reported corrected behavior and basic locking pass |
| Repository audit by implementing agent | COMPLETE; see baseline and evidence below |
| OAuth account management | IMPLEMENTED with synthetic HTTP coverage; real consent blocked by missing reviewed OAuth client configuration |
| Read-only Cloud Shell environment inspection | IMPLEMENTED with synthetic HTTP coverage; live API inspection not run |
| Controlled mock integration | BLOCKED pending an isolated, supported PMTA-to-controlled-sink handoff |
| CS core acceptance | NOT MET; interactive SSH diagnostics and real OAuth/app checks remain open |
| Live transport | BLOCKED / disabled pending separate gates |

## Implementing-agent baseline — 2026-12-01

- **Current AlphaLink deployment target:** `https://cipherglobal.fun` at `20.237.199.185`, confirmed by the root `.env` application URL and matching SSH target; this supersedes the former `baseheavy.shop` references in the historical Gemini notes. No production deployment has yet been run for this slice.

- **Phase / status:** Phase 0 audit complete; safe Phase 1 account management and read-only portion of Phase 2 are implemented and under test. CS core acceptance is not met.
- **Repository:** Worked in `/media/akmed/4CF25768F25754F43/Alphalink`, the checkout containing this package and the referenced `.env` symlink. It is branch `codex/alphalink-fresh-install`, HEAD `d0903f17d837673e42a868213dfd6a016e8f6c1c`, remote `origin` points to the AlphaLink GitHub repository. A separate checkout was the initial shell directory and was not used for changes.
- **Pre-existing work preserved:** Before edits this checkout had 13 modified tracked files, five untracked paths (`AlphaLink_CS_Implementation/`, `apps/api/premium-audit.json`, `apps/api/qa-router.php`, `log_DMS/`, `scratch/`), and an existing deleted layout file. No pre-existing changes were staged or overwritten.
- **Architecture verified:** Global Tests currently dispatch through `AlphaLinkGlobalTestRunner` to the workspace PMTA SMTP listener, or `AlphaLinkGlobalTestNativeSender`; history is persisted only when sender output is returned. `WorkspaceGoogleProject` stores encrypted service-account JSON for Workspace Directory sync. No end-user Google OAuth or Cloud Shell account implementation exists. Existing builders, feedback parser, attempt model, SSH factory, and saved test-address model were inspected; no existing behavior was changed.
- **Local regression baseline:** `GlobalTestsWorkflowTest.php` passes **13 tests / 89 assertions** in the PHP 8.5.12 container. The focused Workspace/PMTA/install regression command passes **112 tests / 1,647 assertions and has 25 pre-existing failures** across Workspace Tool, campaign catalog, and PMTA page expectations. The container run is against the baseline checkout before feature edits. The host PHP 8.3.6 CLI cannot run PHPUnit because DOM and XMLWriter are missing; the PHP 8.5.12 container has the needed extensions.
- **Security/source findings:** Current Google Cloud docs require `https://www.googleapis.com/auth/cloud-platform` for Cloud Shell key registration; the published `addPublicKey` formats list RSA and ECDSA and do not list Ed25519. Cloud Shell documents a 50-hour weekly quota, non-interactive session termination after 40 minutes, a 12-hour cap, and 5 GB persistent `$HOME`. These are documentation checks only; no Google account, Cloud Shell environment, SSH host key, SMTP endpoint, or recipient was contacted.
- **Unresolved live prerequisites:** No end-to-end A2 run, user OAuth consent/client validation, trusted Cloud Shell SSH host-key identity, signed-message hash verification, synchronous PMTA accounting correlation, or supported-use confirmation is established. Live email transport remains disabled.
- **Actual source paths audited:** `apps/api/app/Models/{WorkspaceGoogleProject,WorkspaceGoogleAccount,WorkspaceCampaignTestAddress,CampaignTestMailAttempt,WorkspaceGlobalTestLog}.php`; `apps/api/app/Services/{Workspace/AlphaLinkWorkspaceDirectorySync.php,Campaigns/AlphaLinkGlobalTestRunner.php,Campaigns/AlphaLinkGlobalTestNativeSender.php,Campaigns/PmtaCampaignTestTransport.php,Campaigns/AlphaLinkGlobalTestReverseDnsResolver.php,PmtaSmtpConfigBuilder.php,PmtaVirtualMtaConfigBuilder.php,Analytics/AlphaLinkPmtaFeedbackCsvParser.php,Infrastructure/AlphaLinkInstallerSshSessionFactory.php}`; `apps/api/app/Http/Controllers/Web/WorkspaceGlobalTestController.php`; `apps/api/routes/web.php`; `apps/api/resources/views/console/global-tests/`; `apps/api/resources/views/console/tools/workspace/`; `apps/api/app/Services/Authorization/AccessRolePolicy.php`; `apps/api/tests/Feature/GlobalTestsWorkflowTest.php` and related Workspace/PMTA suites; feature matrix, parity report, blockers, evidence register, and recent Git history.
- **Current validation after implementation:** `CloudShellAccountManagementTest.php`: **11 tests / 86 assertions passed**. Combined with `GlobalTestsWorkflowTest.php`: **24 tests / 175 assertions passed**. The five-suite workspace/campaign/PMTA/SSH regression command returned **112 passed / 25 pre-existing failures / 1,647 assertions**, identical to the recorded baseline. Targeted Pint passed. All HTTP calls in new tests use synthetic responses.
- **Files changed for this slice:** account/event models and migration; account controller/service and sanitized provider exception; account-management Blade view and Global Tests navigation/link; Cloud Shell config and `.env.example`; Global Test CS dispatch guard and disabled selector; focused feature tests. No Workspace service-account model/service or live PMTA configuration was changed.
- **OAuth / API boundary:** No Cloud Shell OAuth client settings were present in the inspected `.env` key names, so no real consent or Cloud Shell API request was attempted. `CLOUD_SHELL_ENABLED` defaults false. Account operations require explicit enablement, client settings, and a secure app URL. The environment read stores only an allowlisted documented state and observation time; it discards SSH host/port/user, public keys, web host, and raw provider bodies.
- **Remaining blockers:** No verified interactive SSH host identity or supported-key bootstrap; no supported-use confirmation for final-hop SMTP; no controlled PMTA sink/correlation or cryptographic DKIM verification; no real OAuth/Cloud Shell app run; no visual light/dark/responsive browser review. Live transport remains locked and crafted CS requests return HTTP 422 before the PMTA sender.
- **Next phase:** Do not add SSH or message handoff until the missing OAuth client, verified host identity/key lifecycle, isolated receiver, and supported-use gates are supplied. Continue with documented safe account/inspection functionality only; do not mark `CS_CORE_IMPLEMENTED` or `CS_MOCK_TRANSPORT_VERIFIED` yet.

## Current AlphaLink server target verification — 2026-12-01

- The root `.env` identifies `https://cipherglobal.fun` and `20.237.199.185`; DNS for the app host resolves to the configured SSH address. A pinned SSH host key was present, and the read-only check used strict host-key verification.
- The host serves `/var/www/alphalink/current` from release `9b70ab8`; `/var/www/alphalink/source` is the clean `injo007/AlphaLink` checkout on the `master` branch, with the installer branch pin also set to `master`.
- The server-local HTTPS `/up` check returned **200**. A public request to `https://cipherglobal.fun/up` returned **403** from this client, so public health is not confirmed by that probe.
- This was a read-only identity check. The CS slice had not yet been deployed at this checkpoint.

## Agent update template
- Phase / status:
- Actual source paths inspected:
- Files changed:
- Test evidence (sanitized):
- Regressions checked:
- Remaining blockers:
- Rollback / cleanup:
- Next authorized phase:
