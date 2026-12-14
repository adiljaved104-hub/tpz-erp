# Project Guidelines

## Project Context

- This project is an ERP and inventory management system built with Laravel and Filament.
- The system uses AED as its currency.
- The business operates one physical warehouse.
- Products are mainly laptops and electronics.
- Inventory may be virtually assigned to employees by brand.
- Products are tracked by title and SKU, not by serial number.
- Average cost must be calculated from completed stock purchases.
- A product's `cost_price` must not automatically become its average cost.
- Returns marked `OK` must return to available inventory.
- Damaged returns must be moved to the Damaged/Safe-T section.
- Gross profit, average cost, and stock value are owner-only information.
- Every employee must have a separate login.
- Important actions must be recorded in activity logs.

## Development Rules

1. Follow Laravel and Filament conventions.
2. Use Eloquent relationships.
3. Never edit an existing migration after it has been used.
4. Create new migrations for schema changes.
5. Never run `migrate:fresh`, `db:wipe`, or other destructive database commands.
6. Never modify the `.env` file without approval.
7. Never expose passwords, API keys, or credentials.
8. Do not install packages without approval.
9. Add validation to every form.
10. Use database transactions for inventory operations.
11. Prevent negative stock.
12. Add authorization for financial and owner-only information.
13. Run Laravel Pint after code changes.
14. Run relevant tests after code changes.
15. Explain database changes before implementing them.
16. Work on one module at a time.
17. Do not deploy or push directly to the `main` branch.

## Mandatory formatting gate

- Use the Laravel Pint version installed by the repository's `composer.lock`. Never change dependency versions for formatting.
- Before committing, run `php vendor/bin/pint <changed PHP files>` and repeat with `--test`. For staged changes, `bash scripts/quality/pint-changed.sh --staged --check` is the final local check; do not bypass it.
- Install the repository hook via `powershell -NoProfile -ExecutionPolicy Bypass -File scripts/quality/Enable-PintHook.ps1` on Windows or `git config core.hooksPath .githooks` on Linux/macOS after reviewing any existing custom hooks. Local hooks do not cover direct GitHub API commits.
- For direct GitHub edits, the TPZ Pint formatting gate generates a verified correction patch if needed. Apply it or use the opt-in bot, then verify the new commit and its full relevant regression CI. Do not interpret formatting on a temporary runner copy as a passing submitted commit.
- No automated pushes to staging, main or forks. No force pushes, migration edits, dependency upgrades or CI bypasses for formatting. Never include a bot token in chat, source code or command output.

## Codex credit efficiency

- Reuse accepted assessments and successful validation evidence while the commit/tree, target baseline, dependencies, environment and test contract remain applicable. Repeat only checks affected by changes, failures or unresolved risks.
- Focus on implementation, targeted local validation and mandatory CI. Avoid duplicate builds, unchanged successful test reruns and restarting completed work; never skip a required gate.
- Use medium reasoning effort for routine tasks where selectable.
- Keep progress updates and documentation concise and proportional to the task.
- Credit savings never weaken security, authorization, inventory or accounting integrity, business rules, migration/protected-file validation, Owner approval requirements or deployment safeguards. All existing project rules remain in effect.

## Risk-aware ERP development

- This policy applies to every ERP improvement in all current and future Codex sessions. Production operational continuity is the highest priority. Preserve existing safeguards and prioritize active operational hotfixes and security remediation.
- Evaluate advantages and disadvantages together. Identify material risks and implement proportionate mitigations as part of the change.
- Consider production stability, performance, security, data integrity, scalability, maintainability and employee experience.
- Prevent regressions with proportionate automated testing of affected behavior and critical business invariants. Reuse applicable successful evidence; always satisfy required CI gates.
- Include recovery safeguards and post-deployment monitoring appropriate to the release risk, with clear success criteria and a response if checks fail. Documentation-only changes require no VPS deployment.
- Before production deployment, disclose unresolved risks and their operational impact to the Owner, and obtain all required authorizations. Do not silently accept risks or weaken security, inventory, accounting, database or deployment protections.
- Prefer the simplest justified implementation. Keep risk notes concise in the existing task or PR; avoid unnecessary architecture, documentation, duplicate builds and repeated unchanged tests.

## Project continuity and knowledge management

- Every Codex/ChatGPT development session must first read `docs/project/README.md`, current status, decisions and the relevant session checkpoint before implementing or resuming work. Consult the existing detailed module references linked there; do not create a competing project history or specification.
- Maintain the relevant entry in `docs/project/data/sessions.json` at meaningful checkpoints: scope/approval changes, completed implementation, an exact work commit or PR, validation result, integration, deployment/recovery, Owner acceptance, a material blocker, or session handback/interruption. Update only changed facts; do not document every tool call or rerun unchanged tests/builds just to produce a record.
- Every checkpoint records completed work; current task/progress; Owner-approved decisions and their scope; PR numbers, branches and exact full commits; validation/deployment outcomes and evidence; remaining blockers; and next actionable steps. Mark unavailable information explicitly unknown. A documentation checkpoint may refer to the preceding exact work commit; derive its own recording commit from Git history rather than inventing a self-reference.
- Keep implemented, validated, merged, deployed and Owner-accepted states separate, per environment and exact candidate/tree. A plan, CI PASS, merged PR, GitHub branch head, snapshot or JSON flag must not be presented as proof of live deployment, fresh runtime health or Owner authorization.
- Update the affected central roadmap, decision/release/issue record when its meaning changes, linking the existing canonical detailed record instead of copying logs or parallel documents. New sessions must be able to resume from these records without asking the Owner to repeat already recorded communications.
- Before a pause, context limit, new session or environment change, record a recoverable authorized checkpoint and its exact branch/commit/PR. Preserve uncommitted work, shared file/session ownership, operational exclusions and existing release windows. Do not reset or overwrite another session's work. Recover existing proposals before duplicating implementation.
- Use the bounded read-only project collector where useful. It may publish sanitized metadata artifacts, never auto-commit/push protected branches, manufacture approvals, change deployment flags or contact a VPS. Reuse applicable CI/assets/evidence and satisfy all existing required gates.
- This repository's visibility applies to project records. Never commit credentials, private keys, confidential customer/employee data, sensitive production configuration, private chat transcripts, signed artifact URLs or raw operational logs. Record only sanitized references to approved restricted evidence.
- Integrate knowledge/governance changes through protected documentation PRs for Staging and Main. Documentation-only work requires no VPS deployment. Do not move protected refs during a conflicting exact-commit operational release; coordinate handback first. Roadmap/documentation approval does not activate deployment automation or replace any existing authorization/security/financial safeguard.
