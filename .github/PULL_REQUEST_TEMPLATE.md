## Summary

<!-- What changed, why, and which area it touches. -->

## Change tier

Large if it touches auth/PoW/consent/announcement/CI/workflows/deploy/security paths, adds or removes dependencies, changes the public API or dataset behaviour, or exceeds 300 changed lines / 15 files. Everything else is small or medium.

- [ ] Small / medium — Layer 1 (agent review) + Layer 2 (WorkerFlow Security + CI) required before merge.
- [ ] Large — Layer 1 (agent review) + Layer 2 (WorkerFlow Security + CI) + Layer 3 (human approval) required before merge.

## Approval ledger

- [ ] Layer 1 — the agent/lead reviewed the diff and approves this PR.
- [ ] Layer 2 — WorkerFlow Security and CI are green.
- [ ] Layer 3 (large changes only) — a human approved this PR in writing on GitHub.

## Security

- [ ] No secrets, tokens, private keys, `.env` files or local `conf/` credentials are included.
- [ ] No plaintext film/music media, packaged archives or security-audit reports are included.
- [ ] Commit author is the PR requester's name, never `DSH Agent`.

## Verification

<!-- Commands run, CI links, screenshots or browser checks. -->
