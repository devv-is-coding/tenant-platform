# Customer API reference

This is the API that an agency's own Flutter app talks to: how the app looks for the agency,
signing customers up and in, their account, their devices, chatting with the agency, and checking in at a tour stop. Each later
customer item (catalog, bookings, payments, refunds, reviews, notifications) adds its endpoints
here when it is built.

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

**Headers.**

| Header | When |
| --- | --- |
| `Accept: application/json` | Always (answers are JSON either way; send it anyway) |
| `Content-Type: application/json` | On a request with a body |
| `Authorization: Bearer {token}` | On every endpoint marked *token* |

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

The customer's account exists twice, kept in step: once here and once in the agency's Firebase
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
| Device (sign-in) | `id`, a number |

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
status. This includes signing up, signing in and signing out, so show the message and keep the
customer on the screen they are on. `GET app-config` says so in advance (`data.agency.read_only`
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
    "agency": { "name": "Dumaguete Branch", "status": "active", "read_only": false, "notice": null },
    "branding": {
      "display_name": "Dumaguete Tours",
      "logo_url": "https://dumaguete.example/tenancy/assets/branding/3fJ8kQ.png",
      "primary_color": "#0E7490",
      "accent_color": "#F59E0B"
    },
    "contacts": { "email": "hello@example.com", "phone": "+63 35 123 4567" },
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
- **`branding`** is always complete, so the app never needs its own fallbacks:
  - a field the agency left empty is the platform's default (maroon `#5B1626`, navy `#1D2B4F`,
    the agency's name);
  - when the plan lacks the branded app (`branded_app` is not in `features`), the whole block is
    the platform's;
  - `logo_url` is `null` when there is no logo to show. Use the app's built-in icon.
  - colours are `#RRGGBB`, upper case.
- **`contacts`** are the agency's support email and phone, each `null` when not set. They are not
  branding, so they are given whatever the plan.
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

### Assistant

#### `GET assistant/context`

**Plan:** `chat`. No token needed: it holds only what the agency publishes.

The facts the app's AI assistant answers from. Give `instructions` to the model as its system
instruction, and the rest as the facts.

```json
{
  "data": {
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

`from_price` is the cheapest available option, or `null` when the listing has none.

### Chat with the agency

The messages are not in this API. The app reads and writes them in Firestore, at the chat's
`firestore_path`, signed in to Firebase as the same customer. This API opens, cancels and closes
the chat.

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

Refusals:

- `404 not_found`: no booking of the customer's has that reference.
- `422` with `errors.qr`: the code is not valid here, the stop is not on this booking, or the
  customer already checked in at it. The key is `qr`, not `code`.
- `422` with `errors.booking`: the booking cannot be checked in in its status.

## 6. Error codes

| Status | `code` | Meaning |
| --- | --- | --- |
| 401 | `unauthenticated` | No token, or one that no longer works or belongs to another agency. Sign in again. |
| 401 | `invalid_credentials` | Wrong email or password. |
| 401 | `invalid_firebase_token` | The Firebase or Google ID token is invalid or expired. |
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
| 409 | `chat_already_open` | One open chat at a time. |
| 409 | `chat_already_taken` | Staff took the chat. Close it instead of cancelling. |
| 422 | `email_required` | The Firebase user has no email. |
| 422 | `profile_incomplete` | Fill in the fields in `error.missing` first. |
| 422 | *(no code)* | Field errors in `errors` (section 3, *Validation*). |
| 429 | `too_many_requests` | Wait the `Retry-After` seconds. |
| 503 | `firebase_unavailable` | Signing in needs Firebase, which cannot be reached. Try again shortly. |
| 503 | `unavailable` | The service is down for a moment. Try again shortly. |
| any | `http_error` | Any other failure. Show the message. |
