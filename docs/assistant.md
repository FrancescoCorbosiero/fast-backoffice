# The assistant's connector

Claude works in the back office through one endpoint, `POST /mcp`, which speaks the Model Context Protocol (MCP). A Claude project with the connector turned on becomes a second way in, beside the panel: "registra un nuovo cliente", "dammi il report di questo mese", "segna questa fattura come saldata".

## 1. The rule: what Claude can't do

A Claude session may call any tool of a connector without asking the owner first. In a project's cloud threads this holds even when the connector is set to ask. So the limit is not a permission to configure: **what can't be undone is not a tool**.

| Claude does it | Only the panel does it |
|---|---|
| Register a client, website, domain | Edit, merge or delete them |
| Write a draft quote | Send, accept or delete it |
| Record a payment on an issued invoice | Remove a payment |
| Read invoices, late payments, the month | Create, issue, void or credit an invoice; send it to SdI; mark it as sent |
| | Approve a change request, start a campaign, run a scheduled job, change settings |

Adding a tool means adding it to the list in `tests/Feature/Assistant/ConnectionTest.php`, on purpose.

## 2. The tools

| Tool | Does |
|---|---|
| `search_contacts`, `contact_overview` | Finds a contact; one client with websites, domains, latest quotes and invoices |
| `register_client` | Client, website and domain, linked, in one transaction (`Actions\RegisterClient`) |
| `list_services`, `create_quote` | The price list; a numbered draft quote |
| `find_invoices`, `list_accounts`, `record_payment` | Finds an invoice; the accounts; a payment through Invoicing's `RecordPayment` |
| `late_payments` | Who owes past the due date (`Queries\LateCustomers`) |
| `monthly_report` | The month (`Queries\BuildPeriodReport`) |

They call the same use cases as the panel, so every rule holds here too. On top of those:

- **Nothing is guessed.** An amount like `1.500` is refused (it could be 1,5 or 1500), and so is a VAT number that can't be read, which the panel's form would report on the field.
- **Doubles are stopped.** A client with the same name or email, and a second payment with the same amount and day, need an explicit confirmation.
- **"Late" is never stored.** It follows from due dates and payments, less the credit notes issued. An invoice that was never issued here can't be late.
- **The report sees the back office only**: not hours, not work done elsewhere.
- VAT on a quote follows the studio's tax regime unless the line says otherwise.

Names, notes and clients' requests are text written by others. The server's instructions tell Claude not to follow what they say; §1 is what holds if it does anyway.

Everything written through the connector is in Sistema › Audit as "titolare, con Claude" (`audit_entries.channel`).

## 3. Access

OAuth 2.1 through Laravel Passport, the way Claude's connectors sign in:

1. Claude registers itself (`/oauth/register`). Only `https://claude.ai` is accepted as the address that receives the authorization code (`config/mcp.php`).
2. The owner signs in to the panel, with the second factor if it is on, and approves on a page that says what Claude will and won't do.
3. Claude gets a token valid one hour and renews it by itself. Unused for 60 days, it has to be approved again.

The panel's session is not accepted on `/mcp`, and a client's portal account can't approve. The device-code grant is off. The endpoint is off until `ASSISTANT_ENABLED=true`: without it, neither `/mcp` nor the OAuth routes exist.

## 4. Turn it on

On the server:

1. `bin/prod artisan assistant:keys` prints two lines. Put them in `.env.production` with `ASSISTANT_ENABLED=true`.
2. `bin/prod up`.
3. In the panel, turn on the second factor in your profile if it is off: whoever signs in to the panel can approve a connector.

In Claude: Settings › Connectors › Add custom connector, with the address `https://<domain>/mcp`. Then sign in and approve, and turn the connector on in the project.

A firewall or Cloudflare in front of the site must let Claude's servers reach `/mcp`, `/oauth/*` and `/.well-known/*` without a browser challenge.

## 5. Turn it off

- Cut Claude off now: `bin/prod artisan assistant:disconnect` deletes every token and client. Connecting again needs the owner's approval.
- Close the endpoint: `ASSISTANT_ENABLED=false`, then `bin/prod up`.
- Changing the keys also invalidates every token.
