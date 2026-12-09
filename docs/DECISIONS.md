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
