---
name: pr-review-post
description: >
  The rules of Symfony AI for drafting and posting a pull request review with
  inline comments, on top of the generic pr-review skill. Use when the user
  says "draft review comments", "post the review" or asks for inline comments
  on a symfony/ai pull request, or when reviewing a bridge.
---

# Posting a review

Read `.agents/skills/pr-review/SKILL.md` first. It contains the method. This skill adds the rules for symfony/ai, and these rules win when the two disagree.

`pr-review` is a copy from https://github.com/symfony/skills, so do not edit it here. Change a rule that applies to any project there. A rule about this repository goes in this file.

## Reviewing

- When a PR adds a constructor argument or an option to a component, check that the AI Bundle config can reach it. When it cannot, propose a follow-up issue rather than blocking the PR. When no comparable bridge exposes such an option, the omission is the convention.
- Compare a bridge with its siblings: parameter names, defaults, trailing slashes and the way the `Factory` normalizes a URL.
- When a change adds a `match` over classes, find the factory or converter that produces those classes and check that the arms cover them.
- A new bridge is not on Packagist yet. Run `php .github/build-packages.php` before you call a failing `composer install` a defect of the PR.
- `self::assert*` inside a static closure is required, since `$this` is not bound there.

## Draft, show, post

- Always show the full draft, the body and every inline comment, and wait for a yes. Do this even when the user already asked you to post.
- The review body is one to three sentences. Each inline comment is one ask plus its evidence. A request about a file or line outside the diff goes in the body.
- Offer small fixes as suggestion blocks. Push to the contributor's branch only when the user asks for it.
- Never `APPROVE` a review that asks for anything. Use `COMMENT` for nits and `REQUEST_CHANGES` when merging as is would be wrong. An approval with an open request lets the PR merge without it.
- Say "Verified locally, all green" and nothing more about the checks you ran. Name a failing test only when the failure is the finding.

## Building the payload

`scripts/build-review.sh` resolves the head SHA and refuses any anchor outside a diff hunk:

```bash
.agents/skills/pr-review-post/scripts/build-review.sh --pr 2368 --body body.md \
  --comment 'src/platform/src/Bridge/OpenRouter/ModelApiCatalog.php:28-33:c1.md' \
  > review.json
```

`references/inline-review.md` has the anchoring rules, the suggestion blocks and the common 422 causes.

## Follow-ups

When the review finds work outside the PR, mention it in the review body and draft an issue. Show the draft, then create it with `gh issue create` after a yes. Use the title format of PRs, such as `[Platform][Bridge] Imperative summary`, and link the PR.

Once the change looks right, `run-examples` is the next check.
