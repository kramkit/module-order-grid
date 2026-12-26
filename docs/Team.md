# Order team labels

Team labels give staff a shared way to mark orders for follow-up. An order can have several labels at once. The approved labels are Priority, Contact customer, Address check, Fraud review, Warehouse follow-up, and Resolved. Resolved is a label staff choose manually.

The **View and Export Team Labels** permission allows staff with the usual order view permissions and access to Order Grid Enhancements to see labels. Grant **Change Team Labels** to staff who assign or remove them, and **View Team Label History** to staff who need to review changes. Both additional permissions require access to view labels.

Each change to the set records the administrator ID and username at the time of the edit, the previous labels, the new labels, and the UTC timestamp. The editor shows up to 50 recent changes, newest first. Clearing the last label keeps the version and history for future changes. If another administrator updates the labels after you open an order, reload the labels before saving your changes.

CSV and Excel XML display the translated names of all assigned labels. After losing label access, switch away from any saved grid view with a team label filter before exporting or selecting all results.

## Admin endpoint contract

Generate both URLs with the Magento backend URL builder. Both actions require an existing order in the current administrator's `sales_order_grid_data_source` and the relevant module permissions.

| Method and route | Parameters | Successful response |
| --- | --- | --- |
| `GET kramkit_ordergrid/label/view` | `order_id`, optional `include_history=1` | `labels`, `version`, translated `options` with `code` and `label` keys, `can_manage`, `can_view_history`, and `history` when requested and permitted |
| `POST kramkit_ordergrid/label/save` | Form body with `order_id`, the previously read `version`, `form_key`, and `labels` as a JSON array of stable codes | `labels` and `version` |

Use `[]` as the `labels` value to clear all labels. The allowed codes are `priority`, `contact`, `address`, `fraud_review`, `warehouse`, and `resolved`. Returned labels are ordered by code. New orders start with version `0`. Each actual change advances the version by one.

A history entry contains `actor_id`, `actor_username`, `old_labels`, `new_labels`, and `created_at` in UTC (`YYYY-MM-DD HH:MM:SS`). The actions return application error messages in the JSON `message` field. Invalid input returns HTTP 400, an unavailable order returns 404, concurrent changes return 409, and unavailable label storage returns 503. Magento applies its standard admin authentication, authorization, and request validation before dispatch.

The module installs three InnoDB tables with Magento declarative schema on the sales resource. The state table holds the version, the assignment table holds approved label codes, and the history table holds the audit log. Each save updates the assignment, version, and audit history in a single transaction. Removing an order removes its label data through foreign key cascades.
