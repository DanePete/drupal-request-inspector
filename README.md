# Request Inspector

## Table of contents

- Introduction
- Requirements
- Installation
- Configuration
- Usage
- Architecture
- API
- Troubleshooting
- FAQ
- Maintainers

## Introduction

Request Inspector shows a developer what happened during their own requests,
on any site, including a live one:

- **Cacheability, in plain words.** Why Dynamic Page Cache did or did not store
  the page, what Page Cache does for anonymous visitors, and what the
  Cache-Control header tells browsers and CDNs. It names the blocks, entities,
  views and elements responsible (the part with max-age 0, the part that varies
  per user, who triggered the page cache kill switch), and lists what became a
  placeholder and why. "Check as an anonymous visitor" renders the same URL
  logged out, without logging you out.
- **Database queries:** count and time, duplicates, the same query repeated
  with different values (the usual sign of loading things one at a time), slow
  and failed queries, and the code and module that ran each one.
- **Outbound HTTP calls** made through Drupal's HTTP client, with their timing,
  status and timeout; slow calls and calls without a safe timeout are flagged.
- **PHP errors and deprecations**, including the silenced deprecations a
  Drupal 12 upgrade needs to see, grouped by the code that calls the deprecated
  API. Errors that the code raising them suppressed with `@` are listed and
  marked as suppressed, but not raised as worth a look.
- **Log entries** written during the request, **memory**, and the time spent in
  each **kernel event listener**. With an opt-in setting, each **hook
  implementation** is timed too.
- AJAX and HTMX requests are captured like pages. A **Server-Timing** header
  puts the totals in the browser's developer tools and in API clients' hands.

It is built to be safe on a live site:

- It is off for everyone. A developer with a restricted permission turns it on
  for their own requests, for a limited time. Every other request costs one
  cheap check of a header and of session data already in memory: measured
  inside real requests, on a development machine shared with other test runs,
  about 3 µs for a visitor and 6 µs for a logged-in user, most of it the first
  use in the request of the header and session objects, which core itself uses
  moments later. Pages take milliseconds. Cached anonymous pages never reach it
  at all.
- The inspected page's markup is never changed. Captures are read on a
  separate page, so neither the page nor its cache entries change.
- What is captured is capped per request, kept in expirable storage, and
  removed automatically. Credentials, cookies, CSRF tokens, session data and
  other secrets are redacted by the rule set out in "What is kept out of a
  capture" below. Secrets in other shapes may not be recognized.
- A capture covers the request up to the end of its response. Work done after
  the response, such as automated cron, belongs to no request in particular
  and is left out.

## Requirements

- Drupal 11.3 or later, or Drupal 12.
- PHP 8.3 or later.
- No other modules. Dynamic Page Cache and Internal Page Cache are explained
  when they are enabled. Drush 13 or later is optional, for the
  `request-inspector:*` commands.

The test suite was run locally on Drupal 11.4 with SQLite and MariaDB, and on
Drupal 12.0.0-beta2 with SQLite; its kernel tests also on PostgreSQL 16.
drupal.org CI runs it on MariaDB, PostgreSQL and SQLite, on the previous minor
release of Drupal 11 and on Drupal 12.

## Installation

Install as you would normally install a contributed Drupal module:

```
composer require drupal/request_inspector
drush en request_inspector
```

See [Installing Drupal Modules](https://www.drupal.org/docs/extending-drupal/installing-drupal-modules)
for more.

## Configuration

1. Give trusted developers the **Use the request inspector** permission.
   Captures contain database queries with their values, request headers and
   log messages, so it is marked as restricted.
2. Optionally, adjust the limits at **Configuration » Development » Request
   inspector** (`/admin/config/development/request-inspector`), which needs
   **Administer the request inspector**:
   - how long the inspector stays on once turned on (default 60 minutes);
   - how long captures are kept (60 minutes) and how many per developer (50);
   - the largest size one capture may take (1 MB) and the number of queries
     recorded in full (1,000);
   - the thresholds for slow queries (50 ms) and slow outbound calls (1 s),
     each between 1 ms and a minute;
   - whether query values, call stacks and the Server-Timing header are
     recorded or sent.
3. Optionally, turn on hook timing in `settings.php`. It adds one check to
   every hook call on the site, for everyone, which is why it is not on by
   default:

   ```php
   $settings['request_inspector_hook_timing'] = TRUE;
   ```

## Usage

1. Go to **Reports » Request inspector** (`/admin/reports/request-inspector`)
   and press **Turn on**.
2. Use the site in another tab or window. Each request you make, AJAX and HTMX
   calls included, appears on the Request inspector page as it happens. The
   list can be paused, and new captures are announced to screen readers.
3. Open a capture to read it. The **Cacheability** section explains each cache
   layer. Enter a path and press **Check as an anonymous visitor** to see what
   anonymous visitors get.
4. Press **Turn off** when you are done, or let it turn itself off.

Inspected responses carry three headers: `X-Request-Inspector-Token`,
`X-Request-Inspector-Url` (the capture's page) and `Server-Timing`.

### API clients and scripts

A client without a browser session (curl, a decoupled front end, a test
script) sends a token in the `X-Request-Inspector` header, together with its
usual credentials. The token names your account and only works on requests
authenticated as you. Create one on the Request inspector page, or with Drush.

The credentials must be ones the route accepts. Core accepts HTTP Basic (the
Basic Auth module) only on routes that allow it, such as JSON:API and REST
resources; on an HTML page such as `/node/1` it answers 403 Access denied, and
the capture is of that 403. With JSON:API and Basic Auth enabled:

```
TOKEN=$(drush request-inspector:token dev)
curl -s -o /dev/null -D - -u dev -H "X-Request-Inspector: $TOKEN" \
  https://example.test/jsonapi/node/article
drush request-inspector:show dev <token from the response> --format=json
```

To inspect HTML pages from a script, log in as a browser does and send the
session cookie with the token instead of `-u`.

That makes a performance budget scriptable: request a page, read the capture,
and fail the build if the query count or the time is over budget.

### Drush commands

| Command | What it does |
|---|---|
| `request-inspector:status` | Settings, and how many captures are stored. |
| `request-inspector:token <user>` | Prints a token for that user's API requests. `--minutes` sets its lifetime. |
| `request-inspector:list <user>` | Lists a user's captures. |
| `request-inspector:show <user> <token>` | Prints a capture's summary, or all of it with `--full`. |
| `request-inspector:reset` | Turns the inspector off for everyone and deletes every capture. `--keep-captures` keeps them. |

Capture IDs made by 1.0.1 and later never start with `-`. One made by 1.0.0
may; Drush would read it as an option, so put `--` before it:
`drush request-inspector:show dev -- -AbC123…`. It opens in the browser as
any other does.

## Architecture

### Activation, and the cheap check

A middleware (`InspectorMiddleware`, priority 45) is the only code that runs on
requests nobody is inspecting. It sits inside the session middleware, so the
session has already been read, and inside Page Cache, so cached anonymous pages
never reach it. It looks for the `X-Request-Inspector` header among the web
server's variables, and for a flag in the session, only if the session has
really been started (an anonymous visitor's is not). Both are lookups in
memory, made with methods earlier middlewares have already used, so a request
pays little more than the call itself. Everything else is injected as a
service closure and is never constructed on those requests, and no other
class of the module is loaded. The anonymous check's own route is recognized
here too, so the render observers can be in place before anything renders:
only for a logged-in user's request that carries the route's CSRF token, so an
anonymous request builds nothing.

A browser activation is a flag in the developer's own session, holding their
user ID, an expiry time and an epoch. A token for API clients carries the same
three, signed with an HMAC keyed on the site's private key and hash salt.
Raising the epoch (the "turn off for everyone" form, or Drush) switches off
every activation at once. Installing the module starts from a random epoch, so
activations made before it was uninstalled never work again.

An activation is only a claim. Just after authentication, the profiler checks
that the logged-in account is the one named and still has the permission;
otherwise it stops and keeps nothing.

### Collecting without paying for it

Nothing is registered in advance. When an inspection starts, the profiler:

- enables core's database statement events (`Database::startLog()`, ending its
  own logging key at once so core keeps no second copy) and listens to them;
- installs an error handler in front of Drupal's, which records each error and
  passes it on unchanged;
- adds a logger to the logger factory;
- swaps the render cache and placeholder generator in the container for
  observers, before the renderer exists. The observers pass every call to the
  same instances, so behavior never changes;
- replaces each kernel event listener with a timed wrapper through the event
  dispatcher's public API, keeping order and priorities;
- adds its own listeners at the points it needs: just after authentication and
  routing, either side of Dynamic Page Cache, and at the start of
  kernel.terminate.

All of it is removed again when the capture is stored. Two pieces are always
present, because they must exist before a request starts:

- A Guzzle middleware, which adds one property read to each outbound call.
- A subclass of core's page cache kill switch, whose `trigger()` checks for an
  observer. Almost no request calls it.

Hook timing needs a subclass of core's module handler, which would add a check
to every hook call, so it is only swapped in when `settings.php` asks for it.
Each class swap happens only while the service still has core's own class; a
site that replaced one keeps its replacement, and the status report says what
cannot be shown.

### Explaining cacheability

The renderer asks the render cache for every element with cache keys before
rendering it, and hands it back with its children's cacheability afterwards.
Those two calls bracket each cacheable subtree, so the observers rebuild the
tree of blocks, entities and views. The placeholder generator is asked about
every element before it renders, which shows each element's own cacheability
too, so uncacheable elements without cache keys (a form, a messages element)
are found and placed inside the subtree that contains them.

Snapshots are taken of the response just before and after Dynamic Page Cache
judges it, and its own test is repeated step by step on the same response.
Page Cache's and Dynamic Page Cache's policies are asked as a whole, for the
authoritative answer, and rule by rule, using the same service tags the chains
are built from. `CacheabilityExplainer` then works out the verdicts and
findings from these plain arrays; it is pure logic and unit tested. The text is
produced when a capture is displayed, so it is in the reader's language.

A 403 or 404 raised while routing never reaches Dynamic Page Cache's request
listener, so Dynamic Page Cache never stores that URL; the error page is built
by a sub-request, which it judges and stores on its own. Drupal 11.4 and later
say so in the header (`UNCACHEABLE (404, sub-request: MISS)`). Drupal 11.3
judges the response before it checks that, so its header for the same page is
the error page's own verdict (`MISS`, `HIT`), or `UNCACHEABLE (poor
cacheability)` when the exception made the page uncacheable, as routing's 404
does. The inspector records the same two facts 11.4 uses (whether the request
reached that listener, and the header the response already carried) and gives
the 11.4 explanation on both, with the header 11.3 sent beside it.

The anonymous check runs on a route of its own, reached with a CSRF token
from the form on the capture page. Core creates the renderer before any
controller runs, so for that route only, the middleware puts the render
observers in place before the request is handled; the check then sees the
whole render and can name the blocks, entities and elements responsible. It
handles the URL as a sub-request inside that request, with the account
switched to anonymous, no cookies and a throwaway session. It never makes an
HTTP request, so it cannot reach another host. Page Cache acts only on main
requests, so it neither serves nor stores the check.
Dynamic Page Cache is told, by a request policy rule added only for the check,
to render the page afresh. The kill switch is released for the check and
restored afterwards, and messages the page adds are removed. Anything the page
writes straight into the developer's own session through the session service
is reported, then undone.

### What is kept out of a capture

The rule, applied to request and response headers, to query parameters (of
the request, of the page it came from, of outbound calls and of URLs in
error messages), to the fields of a form or JSON request body, and to paths:

- **By name.** A header or query parameter whose name contains `token`,
  `secret`, `passw`, `signature`, `session`, `cookie`, `authorization`,
  `credential`, `hmac`, `csrf` or `api-key` (with any separator); ends in
  `key`; has `auth`, `pass`, `pwd` or `otp` as a part of its name; or is
  `key`, `sig`, `code`, `hash` or `ticket`. Each part of an array-shaped
  name counts too (`key[]`, `pass[x]`, `api[key]`). `Set-Cookie` keeps the
  cookie's name only.
- **By value**, whatever it is called: values that start with an HTTP
  authentication scheme (Basic, Bearer, Digest, Negotiate, NTLM, HOBA, Mutual,
  AWS4-HMAC-SHA256, `token`), JSON Web Tokens, and the shapes of Stripe,
  GitHub, Slack and AWS keys. In a query string, where words are common, a
  scheme counts only when a single token follows it, so a search for "basic
  income" is kept. `PHP_AUTH_PW` and the other values PHP decodes from an
  Authorization header are dropped altogether.
- **In core's paths:** the secret part of one-time login links
  (`/user/reset/…`), account cancellation links (`/user/{uid}/cancel/confirm/…`)
  and cron URLs (`/cron/{key}`).
- **Wherever else it turns up.** Every value removed by the rules above, the
  session ID and its hash, and cookie values, if six characters or longer, is
  also replaced anywhere else in the capture before it is stored or handed to
  `ProfileCollectedEvent` subscribers: in query values (core's route cache ID
  holds the path and, until Drupal 12, the whole query string; path alias
  lookups hold the raw path, escaped for `LIKE`, and core's route lookup
  holds it in lower case, so each value is also looked for in those forms),
  log lines, errors and outbound URLs. A body field is never stored itself,
  but the page that receives it may write it to the database, as a settings
  form does with a remote service's key: secret fields are looked for there
  too (form bodies, and JSON bodies up to 1 MB). SQL statements keep
  their identifiers and keywords; only their string literals are scrubbed.
  Cookie and query values that are plain words (letters only, under twelve
  characters, such as `created`) are not looked for elsewhere, since they
  would match unrelated text; they are still redacted where they were sent.
  Where a size limit cut a value short (shown by "…"), the start of a secret
  just before the cut is replaced too.
- **URLs in messages.** URLs in exceptions, log lines and PHP errors (a
  failed outbound call names its whole URL) are stored by the same rules as
  any URL: secret query parameters and any user name and password are
  replaced. The backtrace core adds to the log line of a PHP error keeps its
  calls, never their arguments, which PHP lists unless
  `zend.exception_ignore_args` is on.
- **The anonymous check's path** is stored and shown again by the same rules.
- **Database values:** every value of a query on the sessions table, and,
  when such a query fails, everything after the SQLSTATE in its error, in the
  exception and in the log line (MySQL, MariaDB and PostgreSQL quote values in
  their errors, and core's database exceptions list every value of the
  query); anything that looks like a password hash. Turning off "Record query
  values" keeps all query values out, failed queries' errors, exceptions and
  log lines included: there the values the database quotes (MySQL's
  "Duplicate entry", PostgreSQL's "Key (…)=(…)") and core's list of the
  query's values (print_r() on Drupal 11, "; [:name='…']" on Drupal 12) are
  replaced, and so is the part of the statement a syntax error quotes
  (MySQL's "near '…'", PostgreSQL's "LINE 1: …"), which holds the values
  because core has them written into the statement; what the error is about
  (its SQLSTATE, the constraint, table and column, and the statement) is
  kept. Duplicate queries are told apart by numbers, never by a hash of
  their values that could be checked against a guess. On
  PostgreSQL the values of inserts and updates (upsert queries included)
  are never recorded at all: core's driver binds them to the statement
  itself, so core's query events do not carry them.

Secrets in other shapes, such as a custom header or parameter with an
ordinary name, a token shorter than six characters, or a secret in the path of
another module's page or of an outbound call, may not be recognized and may be
stored as they are. Request and response bodies are never stored.

### Storage

A capture ends, and is stored, as kernel.terminate starts: after the response
has been sent (BigPipe's streamed placeholders included), and before any other
work done after the response, such as automated cron, which belongs to no
request in particular and stays out of the capture. It is stored in
expirable key-value storage under its random token. A small summary goes in a
collection of the owner's own, so the list never loads full captures. The hard
cap on size is enforced by giving up detail in a fixed order (query values,
then call stacks, then all but the slowest 200 queries, then long lists, then
the details), and the capture says what was left out. If PHP stops before
kernel.terminate, a shutdown function stores what was recorded, with the fatal
error.

## API

The module dispatches two events, only on inspected requests:

- `Drupal\request_inspector\Event\InspectionStartedEvent`: an inspection is
  confirmed for this request. Start collecting data of your own.
- `Drupal\request_inspector\Event\ProfileCollectedEvent`: the capture is
  complete. Call `addSection()` to add a table to it, or read it.

See `request_inspector.api.php` for an example. The kernel events whose
listeners are timed are listed in the `request_inspector.timed_events`
container parameter; override it in a site's `services.yml` to time others.

## Troubleshooting

**Nothing is captured.** Check that you have the permission and that the
Request inspector page says it is on. Requests for the inspector's own pages
are never captured. If you turned it on and then logged in as someone else in
the same browser, turn it on again.

**"The renderer had started before the inspector".** A module used the
renderer before the request reached the inspector, so parts of the page could
not be seen one by one. The verdicts are still right.

**The kill switch caller is unknown.** Another module replaced the page cache
kill switch service; the status report says so.

**Module paths look absolute, or a module is not named.** Files are reported
by their real path. Modules symlinked into the site (as Composer path
repositories do) are mapped back to their path under the web root; other
files outside it are shown as they are.

**A capture says it was too big to store in full.** Raise the size limit on the
settings page, or lower the number of queries recorded in full.

**API requests are not captured.** The token must be sent together with the
same account's credentials, and must not have expired. A token stops working
when anyone turns the inspector off for everyone.

**An API request with the token gets 403.** The route does not accept the
credentials it was sent with: HTTP Basic works only on routes that allow it,
such as JSON:API and REST resources. Send the session cookie instead, or use a
route that accepts Basic. The 403 itself is captured.

**A request lists PHP warnings but "Worth a look" does not mention them.**
They were suppressed by the code that raised them (with `@`, as core's asset
controller does for `@stat()`), so the code expected them. They are listed in
the PHP errors section, marked as suppressed.

**A response has no inspector headers.** They are left off any response a
cache could keep for someone else: one marked publicly cacheable, or one
Page Cache could store. The request is still captured, and its capture says
why.

**The status report warns about permissions.** The inspector is for a few
trusted developers. It refuses the anonymous account, and the status report
flags its permissions granted to the anonymous or authenticated role.

## FAQ

**Is it really safe on a live site?** On requests nobody inspects, it runs one
check of a header and of session data already in memory. Inspection itself
costs the inspected developer about 12 to 15 µs per recorded database query in
the module's benchmark (4 to 6 µs of that is core's own query events, and about
6 µs the call stacks, which can be turned off), 16.5 µs per query on a
1,000-query page, and about 1.5 KB of memory per recorded query, and nobody
else anything. These figures were measured on a development machine shared
with other test runs; the benchmarks are in `tests/src/Benchmark`. The capture
is stored after the response has been sent. The inspected page's body is
never changed.

**Does turning it on change what I am measuring?** Slightly: recording call
stacks costs a little time per query, and the capture itself takes some
memory. Cacheability is measured exactly, because the inspector only observes
the render pipeline and never adds anything to the page.

**Why not inject a toolbar into the page, like other profilers?** Changing the
page would change its cacheability and its cache entries, which is what the
module exists to explain.

**Why is hook timing opt-in?** Timing each implementation means replacing
core's module handler for every request, which is a cost everyone would pay.

**Which databases, hosts and themes does it work with?** It issues no SQL of
its own and keeps captures in core's key-value store, so it should work on any
database Drupal supports. Its tests were run locally on SQLite and MariaDB,
and its kernel tests on PostgreSQL; drupal.org CI runs them all on PostgreSQL
too. It writes no files, so read-only file systems are fine. It renders
nothing into the site's own pages, and its admin pages use core's form, table
and details elements, so they follow the admin theme. Times follow each
user's time zone, and right-to-left languages are supported. On a multisite
installation each site keeps its own captures.

**Does it work behind a CDN or Varnish?** Yes. Activation lives in the session
or a request header, never in a cookie of its own that a CDN might strip, and
inspected requests are always authenticated.

## Maintainers

- Dane Petersen - [deadnorth](https://www.drupal.org/u/deadnorth)
