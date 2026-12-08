<!--
SPDX-FileCopyrightText: 2026 Kai Ole Hartwig
SPDX-License-Identifier: MIT
-->

# koh/typo3-poppy

The [Personal Agent Protocol](https://personalagentprotocol.org/docs/1.0/spec)
(Poppy 1.0) for TYPO3 v14. A person's own AI agent finds a site through
`/.well-known/poppy.json`, identifies itself and a pseudonymous user on every
request with a Session JWT, browses the site in that Session, and — where the
site has website users — asks the person to sign in and approve on the site's
own page.

Built on [koh/poppy](https://github.com/ohartwig/poppy) 2, which does the
protocol. This extension provides the TYPO3 side: middlewares, the pages a
website user sees, storage in the TYPO3 database, a site set, and a backend
module with agent feedback.

## What a site gets

| Poppy 1.0 | Here |
|---|---|
| Discovery (3) | `/.well-known/poppy.json`, `/.well-known/oauth-protected-resource` naming the issuer, issuer metadata at `/.well-known/oauth-authorization-server/poppy` |
| OAuth (4) | `POST /poppy/token` and `/poppy/revoke`; Direct Sign-In at `/poppy/authorize` (the site's felogin page, then a consent page listing every requested scope); Device Sign-In at `/poppy/device` (opt-in) |
| Sessions (5) | the `Poppy-Session` header verified at browser join, tasks and feedback; `/poppy/account/agents` signs an agent out |
| Web browsing (6) | `GET`/`POST /poppy/browser-session` and `POST /poppy/browser-session/authorize`: the agent's browser joins its Session with a one-time code |
| Task coverage (9) | `GET /poppy/tasks` with excluded tasks and `POST /poppy/feedback`, listed in *Site Management > Agent feedback* |

**One issuer per site** — `https://{site host}/poppy` — because an
installation often hosts sites of different owners, and an issuer must never
stand for more than one of them. A site needs an HTTPS base on a host of its
own (no path, no port); any other site declares the website alone.

**Signed out by default.** Without a login page a site offers signed-out
Sessions (`auth.disabled`): the agent is a known visitor, nothing more. That
is a complete deployment. With a felogin page, an agent can sign its browser
in as a website user with `poppy:browser-sign-in`. TYPO3 pages cannot apply
OAuth scopes, so by default the scope is described as the user's full access
on the website and `web.unscoped` is set; with `poppy.web.unscoped` off and
`poppy.web.writeScope` set, the agent's browser gets 403 on everything but
GET and HEAD unless the join carried that scope. Further scopes, for services
of the site that accept the access tokens, go in `poppy.scopes`.

Not offered, and therefore not declared: Mediated Sign-In (the agent sends the
user's password), conversations with a Company Agent, Pushed Authorization
Requests, and APIs — other extensions can accept the Session header and access
tokens on their own endpoints through `Koh\Poppy\Typo3\Poppy\CompanyResolver`
and koh/poppy's `ResourceGuard`.

## Install

```bash
composer require koh/typo3-poppy
vendor/bin/typo3 extension:setup
```

Add the set to a site — that, not installing the extension, is what makes the
site speak Poppy:

```yaml
# config/sites/<site>/config.yaml
dependencies:
  - koh/poppy
```

Purge expired records daily, from the scheduler (*Execute console commands*)
or cron:

```bash
vendor/bin/typo3 koh:poppy:purge
```

The extension needs `$GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey']`: the
browser cookie and the DPoP nonces are derived from it. The browser cookie is
`__Host-koh_poppy_browser`.

## Site settings

| Setting | Default | |
|---|---|---|
| `poppy.enabled` | `true` | publish poppy.json |
| `poppy.server` | `true` | run the authorization server; off: `web: {}` only |
| `poppy.organizationName` | website title | the name agents show their users |
| `poppy.browserSession` | `true` | let an agent's browser join its Session |
| `poppy.web.unscoped` | `true` | a signed-in browser has the website user's full access |
| `poppy.web.writeScope` | empty | with `web.unscoped` off: the scope needed for anything but GET and HEAD |
| `poppy.feedback` | `true` | accept feedback |
| `poppy.excludedTasks` | `[]` | entries `Task: how to do it instead` |
| `poppy.loginPage` | `0` | uid of a page with felogin; 0: no sign-in |
| `poppy.signIn.direct` | `true` | offer Direct Sign-In; needs a login page |
| `poppy.signIn.device` | `false` | offer Device Sign-In; needs a login page |
| `poppy.scopes` | `[]` | further scopes, entries `name: description` |
| `poppy.accessTokenTtl` | `3600` | seconds |
| `poppy.refreshTokenTtl` | `7776000` | seconds; 0: until the user disconnects |
| `poppy.clients.allow` / `.block` | empty | client_id URLs or hosts |
| `poppy.dpopNonces` | `false` | require server-issued DPoP nonces |
| `poppy.templateRootPath` | empty | your own Fluid templates for the pages |

The user returns from the login page through `redirect_url`, so felogin needs
`plugin.tx_felogin_login.settings.redirectMode = getpost`.

## Upgrading from 1.x (Poppy 0.2)

Run the database analyzer (`vendor/bin/typo3 extension:setup`): it adds the
access-token and browser-join tables and the new columns, and drops nothing.
Replace `poppy.signIn.directScopes`/`deviceScopes` with the
`poppy.signIn.direct`/`device` switches, and rename `poppy.sessionTokenTtl`
and `poppy.accountTokenTtl` to `poppy.accessTokenTtl` and
`poppy.refreshTokenTtl`. Agents that spoke 0.2 have to move to 1.0; refresh
tokens they hold keep working.

## Security notes

- The machine endpoints run before TYPO3 looks up a frontend session and set
  no TYPO3 cookie.
- Browser join takes a one-time code that only the browser that loaded the
  page can submit (a `__Host-` cookie, `SameSite=Strict`) and only the agent
  can authorize with its Session header; the access token never reaches the
  browser. After a signed-in join the browser is signed in for each request
  only — no TYPO3 session is created, so nothing outlives the Poppy Session,
  and a sign-out takes effect on the next request — and its TYPO3 login
  cookie is cleared, so no earlier login comes back. A signed-out join leaves
  the browser's own login alone.
- Consent pages cannot be framed and are never cached; every decision is a
  POST with a form token. Opening a device link approves nothing.
- The authorization request waits in the TYPO3 session while the user signs
  in; the redirect URI never travels through the browser.
- Agent metadata is fetched through TYPO3's HTTP client with redirects off,
  short timeouts and the address pinned (`CURLOPT_RESOLVE`) after a check that
  it is public. Through a configured proxy the proxy resolves and only the
  pre-flight check applies.
- `KOH_POPPY_PROXY` (an `http://` URL in the environment) gives the metadata
  fetch a proxy of its own, ahead of TYPO3's `HTTP.proxy` and `HTTPS_PROXY`.
  It exists for installations whose egress proxy admits only listed hosts: an
  agent's domain cannot be listed, so the fetch goes to a proxy port that
  admits any host and logs it, while everything else stays on the strict one.

## Licence

MIT. See [LICENSE](LICENSE).
