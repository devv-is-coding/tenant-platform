# Customer API reference

This is the API that an agency's own Flutter app talks to: how the app looks for the agency,
signing customers up and in, their account and devices, the catalog, bookings, payments, refunds,
reviews, the wishlist, notifications, the AI assistant's facts, chatting with the agency, and
checking in at a tour stop.

## Contents

1. Basics: base URL, headers, tokens
2. Signing in
3. Conventions: errors, validation, money, dates, ids, lists
4. Limits: rate limits, plan features, read-only agencies
5. Endpoints
6. Error codes

## 1. Basics

**Base URL.** Every agency has its own domain, and the app calls the API on it:

```
https://{agency-domain}/api/v1/
```

Each agency's app is built for one domain. The API does not exist on the platform's own domain
(404). Customers belong to one agency. A token issued on one agency's domain never works on
another's.

| Where | Agency domain | Example |
| --- | --- | --- |
| Live | `{subdomain}.devv-travels.world`, HTTPS | `https://dumaguete.devv-travels.world/api/v1/app-config` |
| Local Docker stack | `{subdomain}.localhost:8000`, HTTP | `http://dumaguete.localhost:8000/api/v1/app-config` |

The subdomain is the one chosen when the super admin onboarded the agency. An Android emulator or a
phone cannot reach `*.localhost` on the development PC, so build and test the app against the live
domain. Make the domain a build setting (for example `--dart-define=AGENCY_DOMAIN=…`), so the same
code builds each agency's app.

**What else the app needs besides this API:**

- **Firebase**, for signing in with the Firebase SDK and for the chat's messages (section 5,
  *Chat with the agency*). Every agency shares the platform's Firebase project, `devv-travels`.
  Register the Android and iOS apps in it and add their config files (for example with
  `flutterfire configure`). Firebase is also what sends the verification and password-reset
  emails.
- **A web browser** for card payments: Stripe's payment page opens outside the app (section 5,
  *Payments*).
- **No push notifications.** The app reads `GET notifications` (`meta.unread_count` for a badge)
  when it opens and when the customer pulls to refresh.

**Headers.**

| Header | When |
| --- | --- |
| `Accept: application/json` | Always (answers are JSON either way; send it anyway) |
| `Content-Type: application/json` | On a request with a body |
| `Authorization: Bearer {token}` | On every endpoint marked *token* |
| `X-App-Key: {key}` | Always, sign-in included |

**The app key.** One key for every agency's app, which tells the API the request comes from the
app. Without it, or with a wrong one, every endpoint answers `403 invalid_app_key`. It does not
replace the customer's token: send both. Pass it in when building (for example
`--dart-define=APP_KEY=…`) and never commit it. While the platform has no key set, the header is
ignored, so release the app that sends it first. On the web, send it on every request too; browsers
ask permission for the header by themselves, and remember the answer (a day; two hours in Chrome).

**Tokens.** A sign-in returns a plain token (`"12|abc…"`). Keep it in secure storage and send
it as a Bearer token. A token does not expire. It stops working when:

- the customer signs out on that device (`POST auth/logout`),
- they sign out of their other devices from another one (`POST auth/logout-all`),
- they delete their account,
- the agency's Admin signs everyone at the agency out,
- the customer moves to another agency.

A request with a token that no longer works gets `401 unauthenticated`. Send the customer back to
the sign-in screen.

**`device_name`.** Every sign-in asks for one, such as `"Pixel 8"` or `"Maria's iPhone"`. It is
how the customer tells their devices apart in `GET auth/sessions`.

## 2. Signing in

The customer's account exists twice, kept in step: once here and once in the platform's Firebase
project. Firebase sends the verification and password-reset emails. Every sign-in ends the same
way, with a token and the account:

```json
{
  "data": {
    "token": "12|Jm3k…",
    "user": { "username": "maria.santos", "email": "maria@example.com", "email_verified": false, "...": "see GET me" }
  }
}
```

Choose one way in per screen:

| Way in | Call | When |
| --- | --- | --- |
| Email and password, through this API | `POST auth/register`, `POST auth/login` | The app has its own sign-up and sign-in forms |
| Firebase SDK (email/password or Google) | Sign in with Firebase, then `POST auth/firebase` with the Firebase ID token | The app signs in with the Firebase SDK |
| Plain Google | Get a Google ID token, then `POST auth/google` | Google Sign-In without Firebase |

Things to know:

- **Signing up through the API** creates the account in Firebase too, and Firebase sends the
  verification email.
- **A first Firebase or Google sign-in** creates the account here. With Google the email counts as
  verified.
- **A Firebase sign-in with an unverified email** cannot take over an account that already has
  that email (`409 email_not_verified`). The customer verifies the email first, or signs in with
  their password.
- **Anonymous (guest) Firebase sessions** get no account (`403 anonymous_not_allowed`). A guest
  can still browse anything that needs no token.
- **Another agency's customer** is told so only after their password or token is proven:
  `409 account_belongs_to_another_agency`. A wrong password always answers
  `401 invalid_credentials`, so a stranger learns nothing about the email.
- **Agency staff and the super admin** cannot use the app. They get `401 invalid_credentials`
  on a password sign-in and `403 account_not_allowed` on a Firebase one.
- **Firebase down:** a password sign-in still works against the password kept here. A sign-up, or
  a sign-in that must ask Firebase, answers `503 firebase_unavailable`. Try again shortly.
- **Password reset:** `POST auth/forgot-password`, and Firebase emails the link. The new password
  works here from the next sign-in.
- **Email changes** are made in the app through Firebase, which confirms the new address first.
  The account here follows at the next sign-in or `GET me`.

## 3. Conventions

### Errors

Every refusal has one shape, with a stable `code` to match on. The `message` is written for the
customer and can be shown as it is. Never match on the message, which can change or be
translated.

```json
{ "error": { "code": "account_inactive", "message": "This account has been deactivated." } }
```

Some codes carry extra keys inside `error`. For example, `feature_not_in_plan` carries `feature`
and `profile_incomplete` carries `missing`. Section 6 lists every code.

### Validation (422)

Invalid input keeps Laravel's shape: a `message`, and `errors` keyed by field, each with a list of
messages to show beside that field.

```json
{
  "message": "The email field is required. (and 1 more error)",
  "errors": {
    "email": ["The email field is required."],
    "device_name": ["The device name field is required."]
  }
}
```

A `422` with `error.code` (such as `profile_incomplete`) is a domain refusal, not a field error.
Tell the two apart by whether the body has `errors` or `error`.

### Money

Money is always an object, never a float:

```json
{ "amount_minor": 129900, "currency": "PHP", "formatted": "₱1,299.00" }
```

- `amount_minor`: an integer in the currency's minor unit (centavos for PHP), exact for sums and
  comparisons.
- `currency`: the ISO 4217 code. It is the agency's currency.
- `formatted`: ready to show as it is.

Never compute with `formatted`.

### Dates and times

Every timestamp is ISO 8601 with an offset, in UTC: `"2026-12-12T03:15:00+00:00"`. Convert to the
device's local time for display. A missing time is `null`.

### Ids

Records are addressed by public values that never collide between agencies:

| Record | Address |
| --- | --- |
| Chat | `id`, a UUID string |
| Booking | `reference`, such as `"BK-QZTR-104233"` |
| Payment | `reference`, such as `"BK-QZTR-104233-P1"` |
| Device (sign-in) | `id`, a number |
| Listing | `slug` |
| Option, booking question | `id`, a number, meaningful only inside its listing on this agency's domain |

Never build anything on a value's format. Treat each one as an opaque string or number.

### Lists

A list answers a page at a time in one shape: `data` holds the records, `links` the page URLs
and `meta` the counts.

```json
{
  "data": [ { "...": "..." } ],
  "links": {
    "first": "https://dumaguete.example/api/v1/auth/sessions?page=1",
    "last": "https://dumaguete.example/api/v1/auth/sessions?page=3",
    "prev": null,
    "next": "https://dumaguete.example/api/v1/auth/sessions?page=2"
  },
  "meta": { "current_page": 1, "from": 1, "to": 20, "last_page": 3, "per_page": 20, "total": 47, "path": "https://dumaguete.example/api/v1/auth/sessions" }
}
```

| Query parameter | Rule |
| --- | --- |
| `page` | From 1. A page past the end returns an empty `data`. |
| `per_page` | 1 to 100, 20 when not sent. Outside that range: `422`. |

To load more, follow `links.next` until it is `null`. Filters a list takes are listed with it.
They stay in the `links` URLs.

## 4. Limits

### Rate limits

| Endpoints | Limit |
| --- | --- |
| `auth/register`, `auth/login`, `auth/firebase`, `auth/google`, `auth/forgot-password` | 10 a minute per IP address |
| Everything else | 60 a minute per customer (per IP address when there is no token) |

Past the limit: `429 too_many_requests`, with a `Retry-After` header in seconds.

### Plan features

What an agency's app may do depends on the agency's plan. An endpoint outside it answers:

```json
{ "error": { "code": "feature_not_in_plan", "message": "The agency's plan does not include Chat.", "feature": "chat" } }
```

The endpoints below show the feature they need. `GET app-config` lists the features the plan
includes (`data.features`), so the app can hide a screen before the customer opens it. Read it
each time the app opens: a plan can change at any time.

### Read-only agencies

While an agency is paused, suspended or closed, its app can read but not change anything. Every
`POST`, `PUT`, `PATCH` and `DELETE` answers `403 agency_read_only`, with a message that names the
status: show it and keep the customer on the screen they are on. Signing in and out still work
(`auth/login`, `auth/firebase`, `auth/google`, `auth/logout`, `auth/logout-all`), so a customer can
read their bookings. Signing up does not, and nor does a first Firebase or Google sign-in that would
make a new account (`403 agency_read_only`). `GET app-config` says so in advance (`data.agency.read_only`
and `data.agency.notice`), so the app can show the notice as it opens.

## 5. Endpoints

Paths are relative to `/api/v1/`. *token* means the endpoint needs `Authorization: Bearer`.
Every *token* endpoint also refuses a token whose user is not a customer of this agency
(`403 not_a_customer`), or whose account is turned off (`403 account_inactive`).

### The app's setup

#### `GET app-config`

No token needed, and never refused by the plan. Call it each time the app opens, before anything
else: it says how to look, whom to contact, and what the agency's plan includes.

```json
{
  "data": {
    "agency": { "name": "Dumaguete Branch", "status": "active", "read_only": false, "notice": null, "opened_year": 2004 },
    "branding": {
      "display_name": "Dumaguete Tours",
      "logo_url": "https://dumaguete.example/tenancy/assets/branding/3fJ8kQ.png",
      "primary_color": "#0E7490",
      "accent_color": "#F59E0B"
    },
    "contacts": {
      "email": "hello@example.com",
      "phone": "+63 35 123 4567",
      "messenger_url": "https://m.me/dumaguete-tours",
      "address": "12 Rizal Boulevard, Dumaguete",
      "opening_hours": "Mon to Sat, 8 AM to 6 PM"
    },
    "currency": "PHP",
    "features": ["catalog", "inventory", "bookings", "branded_app", "notifications", "team", "audit_log", "qr_check_in"]
  }
}
```

- **`agency.name`** is the agency's registered name. Show `branding.display_name` in the app.
- **`agency.status`** is one of `active`, `pending`, `paused`, `suspended`, `closed`. When
  `read_only` is `true`, nothing can be changed (section 4, *Read-only agencies*). Show `notice`
  and keep the app browsable. An agency still being set up has no app-config yet: every call
  answers `503 unavailable` until it is ready.
- **`agency.opened_year`** is the year the agency opened ("Since 2004"), a number, or `null` when not
  set.
- **`branding`** is always complete, so the app never needs its own fallbacks:
  - a field the agency left empty is the platform's default (maroon `#5B1626`, navy `#1D2B4F`,
    the agency's name);
  - when the plan lacks the branded app (`branded_app` is not in `features`), the whole block is
    the platform's;
  - `logo_url` is `null` when there is no logo to show. Use the app's built-in icon.
  - colours are `#RRGGBB`, upper case.
- **`contacts`** are the agency's support email and phone, Messenger link, office address and opening
  hours, each `null` when not set. They are not branding, so they are given whatever the plan.
  `opening_hours` is free text and may hold line breaks.
- **`features`** are the plan's features, in a fixed order. Hide every screen whose feature is
  missing. An agency with no plan has none (`[]`).

### Sign up and sign in

#### `POST auth/register`

Signs up a new customer of this agency, here and in Firebase, and signs them in. Firebase sends
the verification email.

| Field | Rule |
| --- | --- |
| `first_name` | required, up to 255 |
| `middle_name` | optional, up to 255 |
| `last_name` | required, up to 255 |
| `contact_number` | optional, up to 20 |
| `email` | required, an email, up to 255, no account yet |
| `password` | required. In production: at least 12 characters, mixed case, a number, a symbol, and not in a known breach |
| `password_confirmation` | required, the same as `password` |
| `device_name` | required, up to 255 |

`201` with the token and account (section 2). Refusals:

- `422` with `errors.email`: an account here already has the email.
- `409 email_in_use`: Firebase already has the email.
- `503 firebase_unavailable`.

#### `POST auth/login`

| Field | Rule |
| --- | --- |
| `email` | required, an email |
| `password` | required |
| `device_name` | required, up to 255 |

`200` with the token and account. Refusals:

- `401 invalid_credentials`.
- `403 account_inactive`.
- `409 account_belongs_to_another_agency`.

#### `POST auth/firebase`

Sign in with the Firebase SDK first, then send its ID token (`user.getIdToken()`).

| Field | Rule |
| --- | --- |
| `id_token` | required, the Firebase ID token |
| `device_name` | required, up to 255 |

`200` with the token and account. Refusals:

- `401 invalid_firebase_token`: expired or not valid. Get a fresh ID token and retry once.
- `403 anonymous_not_allowed`.
- `403 provider_not_allowed`: only email/password and Google may hold an account.
- `403 account_inactive`, `403 account_not_allowed`.
- `409 email_not_verified`, `409 account_belongs_to_another_agency`.
- `422 email_required`: the Firebase user has no email.
- `409 account_deleted`: the account with this email was deleted. The agency can restore it.
- `503 firebase_unavailable`.

#### `POST auth/google`

The same as `auth/firebase`, with a plain Google ID token from Google Sign-In instead.

#### `POST auth/forgot-password`

| Field | Rule |
| --- | --- |
| `email` | required, an email |

`202`, whether or not an account has the email:

```json
{ "data": { "message": "If an account has this email, a link to reset its password is on its way." } }
```

Show the message.

### The account

#### `GET me` *token*

The signed-in customer's account. It re-reads Firebase first, so an email verified or changed in
the app shows here.

```json
{
  "data": {
    "username": "maria.santos",
    "email": "maria@example.com",
    "email_verified": true,
    "first_name": "Maria",
    "middle_name": null,
    "last_name": "Santos",
    "full_name": "Maria Santos",
    "contact_number": "09171234567"
  }
}
```

#### `PATCH me` *token*

Changes the customer's details. Only the fields sent change.

| Field | Rule |
| --- | --- |
| `first_name` | required if sent, up to 255 |
| `middle_name` | nullable, up to 255 |
| `last_name` | required if sent, up to 255 |
| `contact_number` | nullable, up to 20 |

`200` with the account, as `GET me` gives it. The email is not changed here. Change it in the app
through Firebase (section 2).

#### `PUT me/password` *token*

| Field | Rule |
| --- | --- |
| `current_password` | required |
| `password` | required, the same rules as signing up |
| `password_confirmation` | required, the same as `password` |

`204`. A wrong current password: `422` with `errors.current_password`. Firebase down:
`503 firebase_unavailable`.

#### `POST me/email/verification-notification` *token*

Has Firebase send the verification email again.

`202` with `data.message`. Refusals: `409 email_already_verified`, `503 firebase_unavailable`.

#### `DELETE me` *token*

Deletes the customer's account, here and in Firebase. Every token it holds stops working at once,
and a chat they have open is ended. The API asks for no password: confirm in the app first.

`204`. The email cannot sign up again until the agency purges the account.

### Devices

#### `POST auth/logout` *token*

Signs out this device: the token sent stops working. `204`.

#### `GET auth/sessions` *token*

The devices the customer is signed in on, most recently used first, as a list (section 3,
*Lists*).

```json
{
  "data": [
    { "id": 12, "device": "Pixel 8", "last_used_at": "2026-12-12T03:15:00+00:00", "created_at": "2026-12-01T09:00:00+00:00", "current": true },
    { "id": 9, "device": "iPad", "last_used_at": null, "created_at": "2026-11-20T11:30:00+00:00", "current": false }
  ],
  "links": { "...": "..." },
  "meta": { "...": "..." }
}
```

`current` marks the device making the request.

#### `POST auth/logout-all` *token*

Signs out every device but this one.

```json
{ "data": { "signed_out": 2 } }
```

### Moving to this agency

A customer of another agency who signs in here gets `409 account_belongs_to_another_agency`.
Offer them a transfer request. The agency they are leaving decides it, and they may still owe it
money or travel. Never plan-gated.

#### `POST auth/transfer-requests`

Proven by credentials, since the customer holds no token here. Send either `email` and `password`,
or `id_token` (a Firebase ID token, for Google customers).

`201` with a token good only for following this request, and the request:

```json
{
  "data": {
    "token": "31|Qx8…",
    "transfer": {
      "id": 7,
      "status": "pending",
      "from_agency": { "name": "Dumaguete Branch" },
      "to_agency": { "name": "Tanjay Branch" },
      "requested_at": "2026-12-12T03:15:00+00:00",
      "decided_at": null,
      "decline_reason": null
    }
  }
}
```

- Asking again while the same request is pending answers `200` with that request and a new
  token, so an app that lost the token can pick it up again.
- `status` is one of `pending`, `released`, `declined`, `cancelled`.

Refusals:

- `401 invalid_credentials`, `403 account_inactive`.
- `409 already_with_this_agency`: they can just sign in.
- `409 transfer_already_pending`: they asked another agency already.

#### `GET auth/transfer-requests/{id}` *transfer token*

The request, as above. Any other token, or another agency's domain, gets `404` or `401`.

#### `DELETE auth/transfer-requests/{id}` *transfer token*

Withdraws a pending request. `200` with it, `cancelled`. Already decided or withdrawn:
`409 transfer_already_decided`.

**Once released**, every token the customer holds stops working, the transfer token included. They
sign in here as usual. A decline comes with `decline_reason`. The customer is emailed either way.
Their bookings and payments stay with the old agency, and are there again if they ever move back.

### Catalog

**Plan:** `catalog`. No token needed: guests may browse.

#### `GET listings`

The agency's published listings, as a list (section 3, *Lists*). Filters:

| Query parameter | Rule |
| --- | --- |
| `type` | `tour`, `visa` or `hotel` |
| `min_price`, `max_price` | In minor units (centavos). Listings with an option priced in the range. |
| `search` | Part of a listing's name (any type), or of a tour stop's place name. Up to 100 characters. |
| `locality` | Part of a tour stop's place name, or a country code (`PH`). Tours only. |
| `from`, `to` | `YYYY-MM-DD`. Tours departing in the window. Stays and visas aren't dated, so they always match. |
| `sort` | `newest` (default), `price`, `-price`, `rating`, `name`, `departure` |

A listing:

```json
{
  "slug": "apo-island",
  "name": "Apo Island Day Trip",
  "type": "tour",
  "summary": "Snorkel with sea turtles…",
  "from_price": { "amount_minor": 129900, "currency": "PHP", "formatted": "₱1,299.00" },
  "image_url": "https://…/apo.jpg",
  "rating": { "average": 4.5, "count": 12 },
  "departs_on": "2027-03-10",
  "returns_on": "2027-03-13"
}
```

- `departs_on` and `returns_on` are dates (`YYYY-MM-DD`), and `null` except on tours.
- `summary` is `null` when the listing has no description.
- `from_price` is the cheapest active option's price, and `null` when the listing has none: it can't
  be booked yet.
- `image_url` is `null` when the listing has no featured picture.
- `rating.average` is `null` when the listing has no reviews.

#### `GET listings/{slug}`

The listing's page: the fields above, plus:

- **`description`:** plain text.
- **`profile`:** what its type adds.
  - tour: `max_adults`, `max_kids`, `baggage_allowance_kg`, `meeting_point`, `inclusions`,
    `departs_on`, `returns_on`
  - hotel: `max_adults`, `amenities`, `check_in_time`, `check_out_time`
  - visa: `processing_days_min`, `processing_days_max`, `validity_days`, `requirements`
- **`options`:** what can be booked, cheapest first: `{id, name, description, availability, price,
  min_nights, max_nights}`. `availability` is `capacity` (seats), `nightly` (rooms) or `unlimited`.
- **`media`:** `{url, type, description, featured}`, in the agency's order.
- **`reviews`:** the 10 most recent: `{customer_name, rating, title, content, created_at}`.
- **`booking_questions`:** what each booking line must answer: `{id, label, type, required,
  choices}`. `type` is one of `short_text`, `long_text`, `number`, `yes_no`, `date`, `choice`.
- **`itinerary`:** tours only, otherwise `null`:
  - `stops`, in order: `{sequence, location, country_code, starts_on, ends_on}`. These always show.
  - `route`: `{sequence, latitude, longitude}` for drawing the map. Only stops with coordinates are
    in it. It is `null` when the plan lacks `itinerary_map`.

An unknown or unpublished listing: `404 not_found`.

#### `GET listings/{slug}/availability?from=&to=`

**Plan:** `inventory`. What is left of each option, for a date picker. `from` and `to` are
`YYYY-MM-DD`, `to` after `from`, at most 62 nights apart (otherwise `422`).

```json
{
  "data": [
    { "option_id": 31, "availability": "nightly", "available": null, "nights": [{ "date": "2027-01-10", "available": 4 }] },
    { "option_id": 32, "availability": "capacity", "available": 12, "nights": null },
    { "option_id": 33, "availability": "unlimited", "available": null, "nights": null }
  ]
}
```

#### `GET destinations`

The places the agency's tours go, for an Explore screen: every stop of a published tour, each place
once, the most visited first. Not paged: all of them come at once.

```json
{
  "data": [
    { "name": "Apo Island Marine Sanctuary", "country_code": "PH", "image_url": "https://…/apo.jpg", "trips": 2 }
  ]
}
```

- `trips` is the number of published tours that stop there.
- `image_url` is the featured picture of the newest of those tours that has one, or `null`.
- `country_code` can be `null`.
- To list a place's tours, send its `name` as `locality` to `GET listings`. That also matches longer
  place names holding it, so it can find more tours than `trips` says.

### Bookings

**Token** on every call. Booking (`POST bookings`) also needs the plan's `bookings`; reading and
cancelling don't, so a customer always keeps their bookings.

A booking:

```json
{
  "reference": "BK-QZTR-104233",
  "status": "pending",
  "payment_status": "unpaid",
  "fulfilment_status": "not_started",
  "rejection_reason": null,
  "reviewed": false,
  "total": { "amount_minor": 99800, "currency": "PHP", "formatted": "₱998.00" },
  "amount_paid": { "amount_minor": 0, "currency": "PHP", "formatted": "₱0.00" },
  "amount_refunded": { "amount_minor": 0, "currency": "PHP", "formatted": "₱0.00" },
  "balance": { "amount_minor": 99800, "currency": "PHP", "formatted": "₱998.00" },
  "expires_at": "2026-12-13T01:00:00+00:00",
  "approved_at": null,
  "cancelled_at": null,
  "created_at": "2026-12-12T01:00:00+00:00",
  "lines": [
    {
      "option_id": 31, "listing_name": "Apo Island Day Trip", "listing_slug": "apo-island",
      "image_url": "https://…/apo.jpg", "option_name": "Solo", "type": "tour",
      "quantity": 2, "nights": null, "starts_on": "2027-03-10", "ends_on": "2027-03-13", "adults": 2, "kids": 0,
      "check_ins": [],
      "unit_price": { "amount_minor": 49900, "currency": "PHP", "formatted": "₱499.00" },
      "line_total": { "amount_minor": 99800, "currency": "PHP", "formatted": "₱998.00" }
    }
  ],
  "refunds": []
}
```

- **`status`:** `pending` (waiting for the agency), `approved`, `rejected` (with
  `rejection_reason`), `cancelled` or `expired`.
- **`payment_status`:** `unpaid`, `partially_paid`, `paid`, `refunded` or `partially_refunded`.
- **`fulfilment_status`:** `not_started`, `checked_in`, `completed` or `no_show`.
- **`reviewed`:** `true` once the customer has reviewed the booking, on any phone, and still after
  the agency hides or deletes the review. Hide "Leave a review" then: a second one is refused.
- **`balance`:** what is still owed.
- **`refunds`:** the money asked back, oldest first (see *Refunds*).
- **`lines[].starts_on`, `ends_on`:** a tour's departure and return, a stay's check-in and check-out,
  or the day another fixed-capacity option is booked for (both the same). `null` for an `unlimited`
  option.
- **`lines[].listing_slug`:** opens the listing's page. `null` when the listing is no longer on sale.
- **`lines[].image_url`:** the listing's featured picture as it is now, or `null`.
- **`lines[].check_ins`:** where the guest is checked in on that line, oldest first, such as
  `[{ "stop": "Apo Island", "checked_in_at": "2027-03-10T03:15:00+00:00" }]`; `[]` when nowhere yet.
  `fulfilment_status` covers the whole booking, so use this to tell a tour from a hotel.
  - tour: one entry per stop scanned, with the stop's name in `stop`. A stop the agency has since
    taken off the route stays.
  - hotel: one entry once staff scanned the booking's code or checked the guest in by hand, with
    `stop` as `null`. A booking's code works once, so with two hotels on one booking both lines show
    that same check-in.
  - visa: always `[]`.
  - A guest the desk checked in by hand on a tour has no stop: only `fulfilment_status` says so.
- **`expires_at`:** the hold's deadline. A `pending` booking that is neither paid nor approved by
  then becomes `expired`. `null` when there is no hold.

#### `POST bookings` *token*

**Plan:** `bookings`. Header **`Idempotency-Key`** is required: a value of up to 200 characters that
the app makes for each booking attempt (a UUID). Send the same key when retrying. The same customer
sending the same key within 24 hours gets the booking it made back, with `200`, and nothing is
booked twice. A new booking answers `201`. No key: `400 idempotency_key_required`.

```json
{
  "lines": [
    { "option_id": 31, "quantity": 2, "answers": { "7": "P1234567" } },
    { "option_id": 40, "starts_on": "2027-01-10", "ends_on": "2027-01-12", "adults": 2, "kids": 1 }
  ]
}
```

| Field | Rule |
| --- | --- |
| `lines` | 1 to 10 lines |
| `lines.*.option_id` | An option of a published listing (`GET listings/{slug}`) |
| `lines.*.quantity` | 1 to 50, default 1 |
| `lines.*.starts_on`, `ends_on` | `YYYY-MM-DD`. Which to send depends on the option: see *Dates* below. |
| `lines.*.adults`, `kids` | Guests: adults 1 to 50 (default 1), kids 0 to 50 (default 0). At most the listing's `max_adults` and `max_kids` for each one booked: `quantity` 2 of a room for 2 adults takes 4. A hotel sets no limit for kids, a visa none at all. |
| `lines.*.answers` | The listing's `booking_questions`, keyed by question `id`. A required question left out fails as `lines.0.answers.7`. |

**Dates.** What a line sends depends on its option's `availability` and its listing's `type`:

| Option | Send |
| --- | --- |
| `nightly` | `starts_on` (check-in) and `ends_on` (check-out) |
| `capacity` on a tour | Neither: it takes the tour's own dates |
| `capacity` on a hotel or visa, such as a New Year package | `starts_on` alone: the day it is for, which the customer picks. Its units are counted on that day. |
| `unlimited` | Neither |

For a `capacity` option that isn't on a tour, `available` in `GET listings/{slug}/availability` counts
every day together. Only booking says whether the chosen day has enough left (`409
option_unavailable`).

Refusals:

- An option that can't be booked, or whose tour has already departed: a field error on
  `lines.N.option_id`.
- A date before today, by the agency's calendar: a field error on `lines.N.starts_on`.
- Not enough left: `409 option_unavailable`, with `error.requested` and `error.available`.
- Rules of the listing (a stay without dates, too many guests, nights outside the option's limits):
  `422 booking_not_possible`, with the reason in `error.message`.

#### `GET bookings` *token*

The customer's bookings at this agency, newest first, as a list (section 3, *Lists*). A customer
who moves away and back finds their old bookings again.

#### `GET bookings/{reference}` *token*

One booking. Someone else's or an unknown reference: `404 not_found`.

#### `POST bookings/{reference}/cancel` *token*

Optional `reason` (up to 500 characters). Allowed while `pending` or `approved`. There is no
cancellation window. Answers the cancelled booking. Otherwise a field error on `approval`.
Cancelling releases the seats or rooms. Money paid is not returned by cancelling: ask for a refund
(`POST bookings/{reference}/refunds`).

### Payments

**Token** on every call. The booking's `balance` (above) is what is still owed.

#### `GET bookings/{reference}/payments` *token*

The payments on the booking, oldest first, as `{"data": [...]}` (not paged: a booking has a few):

```json
{ "reference": "BK-QZTR-104233-P1", "amount": { "amount_minor": 40000, "currency": "PHP", "formatted": "₱400.00" },
  "method": "cash", "status": "succeeded", "paid_at": "2026-12-12T02:15:00+00:00" }
```

`method` is `cash`, `credit_card`, `stripe` or `bank_transfer`. `status` is `pending`,
`succeeded`, `failed`, `refunded` or `partially_refunded`.

#### `POST bookings/{reference}/payment-link` *token*

**Plan:** `stripe_payments`. A Stripe page where the customer pays the **balance** (never the
total) by card:

```json
{ "data": { "url": "https://invoice.stripe.com/i/…", "amount": { "amount_minor": 19900, "currency": "PHP", "formatted": "₱199.00" } } }
```

Open `url` in the browser. Asking again for the same balance gives the same page. Coming back from
the page changes nothing: the payment counts only once Stripe tells the agency it arrived, a few
seconds later. Fetch the booking again to see it. Without the feature in `app-config`'s
`features`, show "pay at the agency" instead: staff record cash and transfers there.

- Cancelled, rejected or expired, or nothing owed: `409 nothing_to_pay`.
- Stripe cannot be reached: `503 payment_provider_unavailable`.

### Refunds

#### `POST bookings/{reference}/refunds` *token*

**Plan:** `bookings`. Ask the agency for money back:

| Field | Rule |
| --- | --- |
| `reason` | Required, up to 2,000 characters |
| `amount` | Optional, in minor units (centavos). Leave it out to ask for everything that can still be refunded. |

Answers `201` with the refund. The booking's `refunds` list shows it from then on:

```json
{ "id": 12, "status": "requested", "type": "full",
  "amount": { "amount_minor": 59900, "currency": "PHP", "formatted": "₱599.00" },
  "reason": "The trip was moved.", "decision_reason": null,
  "requested_at": "2026-12-12T03:00:00+00:00", "decided_at": null, "processed_at": null }
```

- **`status`:** `requested`, then `approved` (perhaps for less: see `amount`) or `rejected` (with
  `decision_reason`), then `processed` once paid out. `failed` means Stripe could not pay it out
  yet. The agency still owes it.
- **`type`:** `full` (everything paid) or `partial`.
- An approved full refund cancels the booking.

The agency decides how the money goes back (cash, transfer or the card). Field errors:

- `refund`: the booking isn't paid in full, nothing is left to refund, or another request is
  still waiting for a decision. One at a time.
- `amount`: more than can still be refunded.
- `reason`: missing.

### Reviews

#### `POST bookings/{reference}/review` *token*

**Plan:** `reviews`. Review the booking's listing, once per booking:

| Field | Rule |
| --- | --- |
| `rating` | Required, 1 to 5 |
| `title` | Optional, up to 100 characters |
| `content` | Optional, up to 5,000 characters |
| `listing` | The slug of the listing reviewed. Required only when the booking has several. |

Answers `201`:

```json
{ "id": 9, "listing": { "slug": "apo-island", "name": "Apo Island Day Trip" }, "rating": 4,
  "title": "Lovely day", "content": "Turtles everywhere.", "created_at": "2026-12-12T04:00:00+00:00" }
```

It shows on the listing at once, and the agency may hide it later. A booking can be reviewed once
it is **paid in full**, whether or not the trip has happened. A cancelled, rejected or expired one
can be reviewed only if money went back on it. Otherwise a field error on `booking` (also once
already reviewed), or on `listing` (missing, or not on the booking).

### Wishlist

**Token** on every call.

#### `GET wishlist` *token*

The customer's saved listings that are still on sale, most recently saved first, as
`{"data": [...]}` (not paged). Each one: `{ "saved_at": "…", "listing": { …a listing… } }` (as in
`GET listings`). A listing taken off sale drops out, and comes back if it returns.

#### `POST wishlist` *token*

**Plan:** `reviews`. `{ "listing": "apo-island" }`. Answers `201` with the saved entry. Saving it
again is harmless. A listing that isn't on sale, or doesn't exist: `404 not_found`.

#### `DELETE wishlist/{slug}` *token*

Takes it off. `204`. Works on any plan, and for a listing no longer on sale.

### Notifications

**Plan:** `notifications`. **Token** on every call.

#### `GET notifications` *token*

The customer's feed at this agency, newest first, as a list (section 3, *Lists*), with
`meta.unread_count`:

```json
{ "id": 88, "type": "booking_approved", "title": "Booking approved",
  "message": "Your booking BK-QZTR-104233 is confirmed.", "booking_reference": "BK-QZTR-104233",
  "read": false, "read_at": null, "created_at": "2026-12-12T05:00:00+00:00" }
```

`booking_reference` is set when the news is about a booking: open it with `GET bookings/{reference}`.
`type` is one of `user_registered`, `profile_updated`, `booking_created`, `booking_approved`,
`booking_rejected`, `booking_cancelled`, `payment_received`, `payment_link_generated`,
`payment_failed`, `invoice_sent`, `refund_approved`, `refund_rejected`, `refund_processed`,
`password_changed`. Treat an unknown type as plain news. A customer who moved here sees this agency's
feed only.

#### `POST notifications/{id}/read` *token*

Marks one read and answers it. Someone else's or unknown: `404 not_found`.

#### `POST notifications/read-all` *token*

Marks the whole feed read. `204`.

### Assistant

#### `GET assistant/context`

**Plan:** `chat`. No token needed: it holds only what the agency publishes.

The facts the app's AI assistant answers from, and the model to ask. Give `instructions` to the
model as its system instruction, and the rest, without `model`, as the facts.

```json
{
  "data": {
    "model": "gemini-3.5-flash-lite",
    "instructions": "You are the assistant in Dumaguete Tours' app. Answer only from the facts given here…",
    "agency": {
      "name": "Dumaguete Tours",
      "contacts": { "email": "hello@example.com", "phone": "+63 35 123 4567" }
    },
    "booking_rules": {
      "deposit_percentage": 30,
      "hold_minutes": 30,
      "needs_agency_approval": true,
      "cancellation_window": null
    },
    "listings": [
      {
        "name": "Apo Island Day Trip",
        "type": "tour",
        "description": "Snorkel with sea turtles…",
        "from_price": { "amount_minor": 129900, "currency": "PHP", "formatted": "₱1,299.00" }
      }
    ]
  }
}
```

- **`model`:** the Gemini model to ask, by the name Firebase AI Logic takes. Never empty. It changes
  when Google retires the one in use, so use what this answers rather than a name built into the app.
- **`listings[].from_price`:** the cheapest available option, or `null` when the listing has none.

### Chat with the agency

The messages are not in this API. The app reads and writes them in Firestore, at the chat's
`firestore_path`, signed in to Firebase as the same customer. This API opens, cancels and closes
the chat.

**Firebase sign-in for the chat.** Firestore lets in only the customer's own Firebase user. A
customer who signed in with `auth/firebase` or `auth/google` already is. One who signed in with
`auth/login` signs in to Firebase too, with `signInWithEmailAndPassword` and the same email and
password (the API keeps the two in step).

**In Firestore**, under `firestore_path` (`chats/{id}`):

| Path | Who writes | Fields |
| --- | --- | --- |
| `chats/{id}` | The server only | `status` (`waiting`, `active`, `closed`, `cancelled`), `customer_uid`, `staff_uid` (`null` until taken), `tenant`, `updated_at`. Listen to it to see the chat being taken or closed. |
| `chats/{id}/messages/{auto id}` | The customer and the member of staff who took the chat | `sender`: the writer's Firebase uid. `text`: 1 to 2,000 characters. `sent_at`: `FieldValue.serverTimestamp()`. No other fields. |

- Read the messages ordered by `sent_at`. A message from the customer has `sender` equal to
  `customer_uid`. Anything else is from staff.
- Messages can be written only while `status` is `active`. They are never edited or deleted.
- Firestore refuses any other write. A write breaking these rules fails with `permission-denied`.

A chat:

```json
{
  "data": {
    "id": "9b2f6c1e-4d7a-4b8e-9f3a-2c5d8e1f7a40",
    "status": "active",
    "firestore_path": "chats/9b2f6c1e-4d7a-4b8e-9f3a-2c5d8e1f7a40",
    "opening_message": "Can I bring my dog on the Apo Island trip?",
    "accepted_by": { "first_name": "Ana" },
    "accepted_at": "2026-12-12T03:20:00+00:00",
    "closed_at": null,
    "created_at": "2026-12-12T03:15:00+00:00",
    "updated_at": "2026-12-12T03:20:00+00:00"
  }
}
```

`status` is one of:

- `waiting`: nobody has taken it yet.
- `active`: a member of staff took it. `accepted_by` names them by first name only.
- `closed`: ended by either side.
- `cancelled`: withdrawn before anyone took it.

#### `GET chat-requests/current` *token*

The customer's open chat (`waiting` or `active`), or `{"data": null}` when there is none. Call it
when the chat screen opens.

#### `POST chat-requests` *token*

**Plan:** `chat`. Asks the agency for a chat.

| Field | Rule |
| --- | --- |
| `message` | required, 1 to 1000 characters |

`201` with the chat, `waiting`. Refusals:

- `422 profile_incomplete`: staff need the customer's name and number first. `error.missing` lists
  the empty fields (`first_name`, `last_name`, `contact_number`). Send the customer to their
  profile, then `PATCH me`.
- `409 chat_already_open`: one open chat at a time. Use `chat-requests/current`.

#### `DELETE chat-requests/{id}` *token*

Withdraws a `waiting` chat. `200` with the chat, `cancelled`. Refusals:

- `409 chat_already_taken`: someone took it just now. Close it instead.
- `403 forbidden`: the chat is no longer waiting.
- `404 not_found`: not the customer's chat.

No plan check, so a chat can still end after the agency's plan changes.

#### `POST chat-requests/{id}/close` *token*

Ends an open chat. `200` with the chat, `closed`. Firestore stops taking messages. The messages
stay readable. Refusals:

- `403 forbidden`: the chat has already ended.
- `404 not_found`: not the customer's chat.

### Check-in

#### `POST check-ins` *token*

**Plan:** `qr_check_in`. Checks the customer in at a tour stop with the code scanned from the
guide's device.

| Field | Rule |
| --- | --- |
| `booking` | required, the booking's `reference` |
| `code` | required, the scanned QR code's text |

`201`:

```json
{ "data": { "stop": "Apo Island", "booking": "BK-QZTR-104233", "checked_in_at": "2026-12-12T03:15:00+00:00" } }
```

`200` with the same body when the customer already checked in at that stop on that booking:
`checked_in_at` is the first check-in's, and nothing more is recorded. So sending again after a lost
answer is safe while the code is still good (five minutes). After that it is refused as expired:
`lines[].check_ins` of `GET bookings/{reference}` says whether the first try counted.

Refusals:

- `404 not_found`: no booking of the customer's has that reference.
- `422` with `errors.qr`: the code is not valid here, it has expired, or the stop is not on this
  booking. The key is `qr`, not `code`.
- `422` with `errors.booking`: the booking cannot be checked in in its status.

#### `GET bookings/{reference}/qr` *token*

**Plan:** `qr_check_in`. The booking's own code, which staff scan to check the guest in at a hotel:

```json
{ "data": { "code": "eyJr…", "expires_at": "2026-12-12T03:25:00+00:00" } }
```

Draw `code` as a QR code. It lives ten minutes and works once, so fetch a fresh one each time the
screen opens, and again after `expires_at`. It carries no name or amount.

- `404 not_found`: no booking of the customer's has that reference.
- `409 qr_unavailable`: the booking is not approved, or it is completed or a no-show.

## 6. Error codes

| Status | `code` | Meaning |
| --- | --- | --- |
| 401 | `unauthenticated` | No token, or one that no longer works or belongs to another agency. Sign in again. |
| 401 | `invalid_credentials` | Wrong email or password. |
| 401 | `invalid_firebase_token` | The Firebase or Google ID token is invalid or expired. |
| 400 | `idempotency_key_required` | Send an `Idempotency-Key` header with the booking. |
| 403 | `invalid_app_key` | The `X-App-Key` header is missing or wrong. Signing in again does not help: the app needs the right key. |
| 403 | `not_a_customer` | The token belongs to staff or the super admin. |
| 403 | `account_inactive` | The account is turned off. Contact the agency. |
| 403 | `account_not_allowed` | The Firebase sign-in belongs to a staff account. |
| 403 | `anonymous_not_allowed` | A guest Firebase session cannot hold an account. |
| 403 | `provider_not_allowed` | Only email/password and Google sign-ins hold accounts. |
| 403 | `feature_not_in_plan` | The agency's plan lacks the feature in `error.feature`. |
| 403 | `agency_read_only` | The agency is paused, suspended or closed. Reading only. |
| 403 | `forbidden` | Not allowed, such as cancelling a chat staff already took. |
| 404 | `not_found` | No such record, or not the customer's. |
| 405 | `method_not_allowed` | The path exists, but not with that method. |
| 409 | `account_belongs_to_another_agency` | Sign in through that agency's app. |
| 409 | `email_in_use` | The email already has an account. Sign in instead. |
| 409 | `email_not_verified` | Verify the email before a Firebase sign-in can join the existing account. |
| 409 | `account_deleted` | The account with this email was deleted. The agency can restore it. |
| 409 | `email_already_verified` | Nothing to send. |
| 409 | `already_with_this_agency` | Nothing to transfer. Sign in instead. |
| 409 | `transfer_already_pending` | A request to another agency is already pending. |
| 409 | `transfer_already_decided` | The request was decided or withdrawn already. |
| 409 | `nothing_to_pay` | The booking is closed, or nothing is owed. |
| 409 | `qr_unavailable` | The booking cannot be checked in: not approved, or over. |
| 409 | `option_unavailable` | Not enough left: see `error.requested` and `error.available`. |
| 409 | `chat_already_open` | One open chat at a time. |
| 409 | `chat_already_taken` | Staff took the chat. Close it instead of cancelling. |
| 422 | `email_required` | The Firebase user has no email. |
| 422 | `profile_incomplete` | Fill in the fields in `error.missing` first. |
| 422 | `booking_not_possible` | The listing's rules refuse the booking; the reason is in the message. |
| 422 | *(no code)* | Field errors in `errors` (section 3, *Validation*). |
| 429 | `too_many_requests` | Wait the `Retry-After` seconds. |
| 503 | `firebase_unavailable` | Signing in needs Firebase, which cannot be reached. Try again shortly. |
| 503 | `payment_provider_unavailable` | Stripe cannot be reached. Try again, or pay at the agency. |
| 503 | `unavailable` | The service is down for a moment. Try again shortly. |
| any | `http_error` | Any other failure. Show the message. |
