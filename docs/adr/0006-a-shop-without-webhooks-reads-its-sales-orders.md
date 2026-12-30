# A shop without webhooks catches up by reading its sales orders, through the webhook handlers

Shipmondo sends webhooks only on its Pro plan, so a shop on Free or Essentials never learns that a sales order was shipped, deleted or cancelled. Every plan has API access, and `GET /sales_orders` returns the same sales order a webhook carries. So a catch-up run reads the sales orders and hands each linked one to the handlers of `orders/status_update`, as if the webhook had arrived, instead of mapping sales orders onto Sylius in code of its own. Every handler checks before it changes anything, so reading a sales order again changes nothing. The frequent run reads the sales orders updated in the last hour, and a daily check reads the sales order of every open order by id, catching what the frequent runs missed, so neither needs stored state.

## Considered Options

- **Shipmondo Pro**: costs every shop on Free or Essentials more, and its webhooks still say nothing about the orders 1.x uploaded or about webhooks lost while a shop was down.
- **A sync of its own** that maps a sales order's statuses onto Sylius: a second copy of what the handlers do, which a shop's own handlers wouldn't reach.
- **Storing when the last run started**, and listing from then on: no gap whatever the schedule, but state to keep and repair. The daily check makes a fixed window enough.

## Consequences

- The catch-up run never acts on payments: a sales order shows only its current payment status, which can't tell a capture from a mark as paid. A shop without webhooks learns of captures and voids from its payment provider.
- A shop's own `status_update` handler also gets sales orders that no webhook brought.
- The daily check leaves out orders placed more than two years ago, on every plan, since Shipmondo drops sales orders after two years on Free and Essentials and answers 404 for them as for a deleted one. On Pro, which keeps them four years, years three and four are skipped.
- An order whose sales order is gone or cancelled in Shipmondo is only logged, until #122.
- A run makes at most 50 requests a minute, half of the API key's limit, which the upload run shares.
