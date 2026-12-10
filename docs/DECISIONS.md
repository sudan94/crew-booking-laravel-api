# Decisions

Trade-offs made on purpose, with the reason. The README links here.

## Introspection stays on in production

**Decision (2026-12-09):** GraphQL introspection is enabled on the live Railway demo.

**Why:** this is a portfolio project. The point of the live demo is that a recruiter or engineer can open GraphiQL, browse the schema in the docs panel, get autocomplete, and try queries. GraphiQL needs introspection for all of that; without it the page is a blank text box.

**The cost:** introspection lets anyone map the whole schema: every type, field and argument. For a private API that is free reconnaissance for an attacker, which is why turning it off in production is the usual advice.

**Why the cost is acceptable here:**
- The schema holds no secrets. Every query and mutation except `login` needs a token (`@guard`), so knowing a field exists doesn't let you call it.
- Authentication runs before argument validation (`AuthenticateFirstDirective`), so an anonymous caller can't use validation errors to probe which IDs exist.
- Depth (15) and complexity (20,000) limits still apply. Introspection was measured at depth 11, so it fits under the limit; abusive queries don't.

**How to switch it off:** set `LIGHTHOUSE_SECURITY_DISABLE_INTROSPECTION=true`. `tests/Feature/GraphQL/IntrospectionTest.php` covers both settings.

## Railway is configured in the dashboard, recorded in docs/DEPLOY.md

**Decision (2026-12-10):** no `railway.json`. The Railway services are set up by hand, following the checklist in [DEPLOY.md](DEPLOY.md).

**Why:** Railway deprecated `railway.json` ("Config as Code"); existing files are read only until 2027-01-01. Its replacement, "Infrastructure as Code", is a TypeScript file applied with the Railway CLI and an npm package. That's a lot of Node tooling to add to a PHP project for three services. The checklist keeps the setup reviewable in the repo without it.

**The cost:** the settings can drift from the doc, because nothing applies them automatically.

## The live demo has public logins and writable data

**Decision (2026-12-10):** the demo seeds `planner@example.com` and `crew@example.com` with the password `password`, and the README prints them.

**Why:** a recruiter has to be able to log in and try `createBooking`, including the conflict error, without asking me for an account.

**The cost:** anyone can create and cancel bookings, so the demo data drifts over time. Nothing else is exposed: the users are fake, and the demo shares no secrets with anything else. To reset it, re-seed the database (see DEPLOY.md).

## Confirmation emails are logged in production, not sent

**Decision (2026-12-10):** on Railway `MAIL_MAILER=log`, so the queued `BookingConfirmed` email shows up in the worker service's logs.

**Why:** the demo users have fake addresses, so real delivery would only bounce, and a mail provider adds an account and secrets for nothing. Locally, the same email goes to Mailpit.
