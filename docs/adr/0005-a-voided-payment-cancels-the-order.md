# A voided payment cancels the order

When Shipmondo voids a sales order's payment, the plugin cancels the Sylius order, though deleting a sales order in Shipmondo is not a cancellation. A deleted sales order is uploaded again, but a void ends the authorization for good: Shipmondo can no longer capture it, and the shop doesn't let the customer pay again. Sylius 1 moves an order's payment state to cancelled only as part of cancelling the order, and its unpaid order expiry cancels the order too. Cancelling only the order's payment state left the gateway payments authorized, other payments such as gift cards spent, the stock on hold and the order new, with nothing to move it on. Cancelling the order settles all of that and, as on any Sylius cancel, deletes the sales order in Shipmondo. Every void counts as a full void, and a void of an order whose payment was captured changes nothing.

## Considered Options

- **Cancel only the order's payment state**, as v2.0.0-alpha.1 did: the order is left half cancelled.
- **Also cancel the gateway payments**: Sylius then adds a replacement payment that nobody can pay, and the stock and the gift card balance stay held.
- **Leave the handler and document that an admin cancels the order**: every void then waits for an admin who notices it.
