---
paths:
  - '.github/**'
---

# Github

## Commit messages follow Conventional Commits
Applies to every commit, not only to files under this path (commits touch no single file).
- Format `<type>(<scope>): <short description>`, e.g. `feat(auth): add Google authentication`, `fix(booking): resolve payment status issue`.
- Types: `feat` (new feature), `fix` (bug fix), `refactor` (restructuring, no behavior change), `style` (formatting, styling or UI-only), `docs`, `test`, `perf`, `build` (build system, dependencies, Docker, build configuration), `ci`, `chore` (general maintenance), `revert`.
- Lowercase type, scope and description; imperative wording (`add`, `fix`, `update`, `remove`); concise, preferably under 72 characters; never vague (`update`, `changes`, `fixed stuff`, `misc`).
- Inspect the actual changes first and choose the type from them. Use a scope when it makes the change clearer, never forced. Mark breaking changes with `!`: `feat(api)!: change response format`.
- Commit only when the user explicitly asks or the task requires it, and follow the branch rules below.

## Branch names and branch workflow
Applies to every branch, push and pull request.
- Name branches `<type>/<short-description>`, or `<type>/<issue-number>-<short-description>` when the work tracks a GitHub issue: lowercase, words separated by hyphens, concise and specific (`feature/42-tenant-directory`), no spaces, vague names or unnecessary dates.
- Types: `feature/`, `fix/`, `hotfix/` (urgent production fixes), `refactor/`, `docs/`, `test/`, `chore/` (maintenance, dependencies, tooling), `style/`, `perf/`. `main` is stable, production-ready code; `develop` exists only if the project uses that workflow. Branch and commit prefixes differ: branch `feature/tenant-management`, commit `feat: implement tenant management`.
- Create a branch when the task, its risk or the project's workflow warrants it, not for every small action. First inspect the current branch, the working tree and the repository's instructions, and follow the documented branching strategy; never add `develop` or another permanent branch unnecessarily.
- Prefer feature branches and pull requests for changes that need isolation or review. Never commit directly to `main` unless the user or the established workflow explicitly permits it.
- One sub-branch per push: put all the work in hand on a single sub-branch off `main` (never on `main` itself), with one commit per piece of work (a fix, a feature, dependency updates, CI…), and push that sub-branch. Never split the work across several branches, even when the pieces are independent (the user's rule, 2026-11-24).
- Never switch branches when that could overwrite, discard or interfere with uncommitted user changes; never discard user changes or run destructive Git operations without explicit authorization; never create, rename, delete or switch branches without considering the user's workflow. Do not rename or delete existing branches just to enforce these names.
- Before every `git push`, update `PROGRESS.md` (the user's rule, 2026-12-11). It is gitignored, so it is never part of the commit; update it before the push all the same. Add a dated entry at the top of its *Log* (newest first): the branch, each commit's short hash and what it built, and the user's request in their words. Bring its *Last updated* line and its *At a glance* row up to date (branch, number of commits, pushed, pull request or not yet). When the push finishes an item, move that item's section here from `TODO.md`, with its *Built as* notes. Then update `TODO.md` as *After Finishing a Task* in `CLAUDE.md` says.
- Cleanup, without asking: when creating a new sub-branch, check `git branch --merged main` and delete the merged branches except the single most recently merged one, kept as a rollback point. Never delete a branch not merged into `main`, or the one checked out.
