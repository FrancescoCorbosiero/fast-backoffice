# Contact forms into Leads

The server of a site hands over each request of its contact form to the back office, which makes a lead of it. The browser never calls this: the secret would be public.

## The call

`POST https://<back office>/webhooks/leads`, JSON in UTF-8, with the header `X-Signature-256`: the hex HMAC-SHA256 of the exact bytes of the body, keyed with `LEADS_WEBHOOK_SECRET`.

| Field | |
|---|---|
| `submission_id` | Required. A UUID made once per request and kept on a retry: the same one is handled once |
| `site` | Required. The domain of the site, e.g. `studio.example.it`. The lead's source is "Modulo " and this |
| `name`, `email`, `message` | Required |
| `phone`, `company` | Optional |
| `details` | Optional. An object, label → answer, for anything else the form asks (topic, budget, domain, page). Labels as the owner should read them, at most 20 |
| `honeypot` | The value of the field that people don't see. Filled in: nothing is recorded |

| Answer | Meaning |
|---|---|
| 200 `created`, `updated` | A new lead, or a note on the open or lost lead with that email |
| 200 `spam`, `ignored`, `duplicate` | Kept as a lost lead; dropped; already handled |
| 401 | Missing or wrong signature, or no secret configured |
| 422 | A required field is missing, or the email is not an address |
| 429 | More than 60 calls a minute from one address |

The site answers the visitor without depending on this call: a short timeout, and the email it already sends stays as the safety net.

## What happens to a request

- It is to answer today, so an unanswered one is in the next morning's email (`leads.follow-ups`).
- Anyone can type anyone's email: a request only adds a note, and never changes a lead's name, phone or other details. A lost lead that writes again is reopened, unless it was lost as "Spam".
- Someone who is already a client gets a new lead, which says so.
- Three links or more, markup for links, or an address in the name: it looks like spam, and is kept as a lost lead with the reason "Spam". It can be reopened.

## Turn it on

1. `bin/prod leads-key` makes the key, saves it in `.env.production` as `LEADS_WEBHOOK_SECRET`, restarts what needs it and shows it. Run again, it only shows the key: it never replaces one.
2. The same value in the sites' own environment, never in a repository.

To change the key, empty `LEADS_WEBHOOK_SECRET` in `.env.production` and run `bin/prod leads-key`. Until the sites have the new one, their requests are refused (401) and only the sites' own emails arrive.
