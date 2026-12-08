# Security Policy

## Supported versions

Omni Leads has no versioned releases yet. Only the latest commit on `main` receives security fixes.

## Reporting a vulnerability

**Please don't open a public issue, discussion or pull request for security problems.**

Report them privately through GitHub: on the repository page, go to **Security › Report a vulnerability** (or open [a new advisory](https://github.com/ojessecruz/omni-leads/security/advisories/new)). Include:

- what is affected (route, Livewire component, job, webhook, API endpoint…);
- steps to reproduce or a proof of concept;
- the impact you see (data exposure, account takeover, sending WhatsApp messages as another user…).

You can expect a first answer within a few days. Once a fix is merged and deployed, the advisory is published with credit to you, unless you prefer to stay anonymous.

## Scope

In scope: this repository's code, its production `Dockerfile` and the CI workflows.

Out of scope: third-party services the app talks to (Google Places, Apollo, Hunter, Evolution API, the AI provider), unless the problem is in how Omni Leads uses them; and findings that need a compromised server or a stolen session.

Never include real API keys, tokens or personal data in a report. If you find a leaked secret in the repository, report it the same way.
