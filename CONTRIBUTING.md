# Contributing to HAM Service Network (Satellite)

## Pull requests are mandatory

Every change to this repository must be submitted through a pull request. Do not push commits directly to `main`.

All pull requests must pass:

- **CI** (`.github/workflows/ci.yml`): PHP syntax, the full test suite, and the strict OpenAPI contract check.
- **WorkerFlow** (`.github/workflows/workerflow.yml`): scans every tracked file for secrets, credentials and security-impacting repository content using `bin/security-scan.py`.

## Tiered approval

### Small or medium changes

1. **Layer 1 — agent/lead review:** the agent reviews the diff and approves it.
2. **Layer 2 — WorkerFlow + CI:** both checks are green.
3. Merge into `main` after both layers approve.

### Large changes

1. **Layer 1 — agent/lead review:** the agent reviews the diff and approves it.
2. **Layer 2 — WorkerFlow + CI:** both checks are green.
3. **Layer 3 — human approval:** a human approves the PR on GitHub.
4. Merge into `main` only after all three layers approve.

A change is **large** when it touches authentication, proof-of-work, consent/announcement, CI/workflow, deployment or security-sensitive paths; adds or removes dependencies; changes public API or dataset behaviour; or exceeds **300 changed lines or 15 files**. Other changes are small or medium.

## Commit identity

Do not commit as `DSH Agent`. Use the PR requester's identity — for this repository, the GitHub account `AZUREGRP` (`112012201`), configured locally as the repository's `user.name` / `user.email`.

## Secrets and sensitive content

Never commit credentials. Local credentials belong in git-ignored files (`conf/config.php`, `conf/cdn.php`, `conf/media.php`, `conf/bing.php`, `conf/cap.env*`, `.env*`) or repository secrets. Plaintext film/music media, packaged archives (`*.tar.gz`, `*.zip`) and security-audit reports are likewise kept out of git. WorkerFlow must be clean before any merge.
