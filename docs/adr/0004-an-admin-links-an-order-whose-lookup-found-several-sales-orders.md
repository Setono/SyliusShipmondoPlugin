# An admin links an order whose sales order lookup found several sales orders

When a sales order lookup finds several sales orders with an unlinked order's order id, the order stays unlinked (ADR 0003). Some may be duplicates of the order's own sales order, and some may be another shop's on the same Shipmondo account. That used to leave the order unlinked for good, named only in an error that every upload run logged again. Now the order records the ids of the sales orders the lookup found, and the order page shows them. An admin links the order to the one that is its own. The link runs a fresh lookup and links only if that lookup still finds the chosen sales order. It then does what a lookup's link does: the order catches up on the sales order, and if the order was cancelled in Sylius, the sales order is deleted and the order becomes cancelled. An admin who deletes the duplicates in Shipmondo also settles the order, since a later lookup then finds one.

## Considered Options

- **Delete the duplicates in Shipmondo, with no action on the order page**: it works only when every sales order found is the order's own. When one is another shop's, deleting the rest makes the next lookup link the order to the other shop's sales order, and delete it if the order was cancelled in Sylius.
- **Link to the recorded id without calling Shipmondo**, as an admin's retry of a failed upload does: the order wouldn't catch up on what Shipmondo did to the sales order while the order was unlinked, so an admin's link would differ from a lookup's.
- **Fetch only the chosen sales order**: it doesn't check that the sales order still carries the order's order id, as a lookup does.
- **Search Shipmondo when the order page renders**, and store nothing: the page would wait on Shipmondo, up to the client's time limit, and within the lookup's ten-minute delay it could show a misleading none or one.
- **Record what every lookup finds**: the order's version would move on every upload run, which the upload and the lookup read as a change to the order.
- **An "upload again" action for when none of them is the order's own**: one wrong click ships the order twice.

## Consequences

- The ids are written only when the set a lookup finds changes, and cleared whenever the order's Shipmondo state changes. A failed lookup leaves them as they are.
- The error is logged when a lookup finds several sales orders for the first time, or a different set; finding the same ones again is logged at info.
- When none of the sales orders found is the order's own, nothing settles it. Giving each shop its own order id prefix avoids that.
- This narrows ADR 0002's rejected option "let an admin link the order": the automatic lookup still settles every other unlinked order.
