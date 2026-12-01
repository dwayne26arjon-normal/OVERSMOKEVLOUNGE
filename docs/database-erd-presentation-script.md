# ERD presentation script

## About this diagram

The [editable Draw.io diagram](./database-erd.drawio) and matching [print-ready ERD](./database-erd.svg) are designed for **A3 landscape** printing. Use “Fit to page” if printing from a browser. It shows the core application tables; Laravel infrastructure tables such as sessions, cache, jobs, and password resets are left out to keep the diagram readable.

## Presentation script (about 2 minutes)

“This diagram shows how the Oversmoke V Lounge database supports the main parts of the application: customer accounts, the product catalog, orders, refunds, customer support, notifications, and admin activity tracking.

I’ll start with **users**. A user can place multiple orders. The order stores the customer and delivery details used at the time of purchase, along with the payment method, status, and totals. An order can contain multiple **order items**. Each order item keeps a snapshot of the product name, price, image, and selected color, so the order history remains understandable even if the product listing changes later.

The catalog is split between **products** and **product variants**. One product can have many variants, each with its own name, stock, and image. Order items refer back to a product when it still exists, but that link is optional because the saved order snapshot must remain even if a product is removed.

An order may have one **refund request**. A refund request records why the customer asked, the amount and payment method used for the refund, and which staff members reviewed or completed it. A refund can also have multiple **refund evidences**, such as uploaded files.

For customer service, each user can have one **support chat conversation**, and that conversation can contain many **support chat messages**. Messages record who sent them and whether they have been read. The **notifications** table uses Laravel’s polymorphic format, which means it can notify different kinds of records rather than having a normal foreign key to only one table.

Finally, **admin activity logs** record which user changed a product, what changed, and the reason. The user and product links are optional so the log can remain available even if either record is later removed.

The labels show the key structure: PK means primary key, FK means foreign key, and the numbers on the relationship lines show whether a link is one-to-one, optional, or one-to-many. Overall, the design keeps the live catalog separate from purchase history while preserving enough information to track orders and admin actions.”

## Quick terminology

- **Primary key (PK):** the unique ID for a row in its table.
- **Foreign key (FK):** a field that links a row to another table.
- **Nullable / optional FK:** the link can be empty, for example after a linked product is deleted.
- **Polymorphic notification:** a notification can belong to different model types; the type and ID are stored together instead of using a conventional single-table FK.
- **Snapshot:** copied product or customer details saved at purchase time so history does not change when the live record changes.
