# Git push on Windows (agents + Local Sites)

## Default (releases): PR, then tag

Remotes are already SSH (`git@github.com:…`). Geo Core `main` is protected by repository ruleset **29187372**, so a direct push to `main` is rejected (`GH013: Repository rule violations found … Changes must be made through a pull request.`). Releases go through a pull request, and only the tag is pushed:

```bash
# 1) Version bump on a release branch, pushed as a branch (not main)
git commit -m "…"
git push -u origin release/VERSION
gh pr create --base main --head release/VERSION --title "Release VERSION: …"

# 2) Merge the pull request with a merge commit
gh pr merge PR_NUMBER --merge

# 3) Tag the merged commit on main, and push only the tag
git fetch origin
git tag -a "vVERSION" -m "Release VERSION" origin/main
git push origin "vVERSION"
git ls-remote --tags origin "vVERSION"
```

**Never** `git push origin main`. The tag must point at the merged commit on `main` (`git rev-parse origin/main "vVERSION^{commit}"` shows the same SHA twice). A local tag without push does **not** run `publish-update.yml`.

**No agent pushes to main or creates/pushes a release tag without Paul's explicit approval.**

## Fallback: diagnostic script

If plain `git push` fails or hangs, use **`scripts/git_push.py`** (60s timeout + structured diagnostics):

```bash
python scripts/git_push.py --ref v1.2.3
```

Preflight only: `python scripts/git_push.py --diagnose-only`

## What the script does

1. Detects **HTTPS** `origin` → optional convert to SSH (`--fix-https-remote`, **off** by default).
2. Optional SSH test with `--diagnose-only` only.
3. Without `--ref`: pushes the branch if it is **ahead**. With `--ref` (release mode): pushes only the `--ref` tag(s) that are missing on origin, and never the branch or `main` (plain `git push`, no SSH env overrides).
4. Runs `git push` with **60s timeout** (classifies `GIT_HUNG` instead of hanging forever).
5. On failure, prints **`=== GIT PUSH DIAGNOSTIC ===`** with `failure_class` and `recommended_fix`.

## Agent rules on failure

1. **Read the diagnostic block** — do not retry the same command until `recommended_fix` is applied.
2. **Fix the root cause** (SSH key, remote URL, fork exhaustion, etc.), then retry plain push or `git_push.py`.
3. **Do not** loop plain `git push`, background hung pushes, or `cmd.exe` workarounds.
4. **One repo at a time** unless using `push_geo_family.py` (already sequential).

## Failure classes

| Class | Meaning | Typical fix |
|-------|---------|-------------|
| `HTTPS_REMOTE` | HTTPS origin (Credential Manager hang) | Auto-fixed to SSH; if not, `git remote set-url origin git@github.com:reactwoo/<repo>.git` |
| `SSH_AUTH` | No SSH key for BatchMode | `ssh -T git@github.com`, `ssh-add`, start ssh-agent |
| `SSH_NETWORK` | Timeout reaching GitHub | Network/VPN/firewall |
| `GIT_HUNG` | Push exceeded 60s | Kill stuck git; ensure SSH remote |
| `GIT_SEGFAULT` | Windows Git Bash crash (139 / -1073741819) | Fresh shell; close extra terminals |
| `FORK_EXHAUSTED` | `fork: Resource temporarily unavailable` | Sequential pushes; close hung agents |
| `PUSH_REJECTED` | Non-fast-forward | `git fetch`, pull/rebase, then push |
| `PUSH_REJECTED` | `GH013` repository rule violation (direct push to protected `main`) | Do not retry. Open or merge a pull request; push only the `v*` tag after the merge |

## SSH remotes

Every ReactWoo repo should use:

```text
git@github.com:reactwoo/<repo>.git
```

## Related

- Cursor rule: `.cursor/rules/git-push-windows.mdc`
- Geo Core releases: `docs/releases-and-git-tags.md`
- Wrapper: `bash scripts/push-main.sh` → calls `git_push.py`
