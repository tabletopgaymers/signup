# TG UI components and behaviors

| Use | Start with |
| --- | --- |
| Page frame, accessible skip link, responsive navigation | `x-tg-ui::app.shell` with a title, navigation links and optional slots. |
| Page and panel layout | `x-tg-ui::app.page-heading`, `heading-row`, `panel`, `panel-stack`, `collapsible-panel`, and `detail-list` in the `tg-ui::app` family. |
| Buttons and labeled fields | `x-tg-ui::app.action` and `x-tg-ui::app.field`. Set an accessible name on icon-only buttons. Provide the control, its name, and help/error text in the caller. |
| Tables | `x-tg-ui::app.table-region` for a scrollable, labeled region around your own table. Add `x-tg-ui::app.items-table` if your prepared rows use the item, group and values contract documented in the [class](src/View/ItemsTable.php). |
| Status | `x-tg-ui::app.status-badge`. Customize the status-to-tone map in published `config/tg-ui.php`. |
| Multi-step UI | `x-tg-ui::workflow.steps` for links between pages, and `tabs` with `tab-panel` for switching in place. Each tab group needs its own ID prefix. |
| Workflow progress | `x-tg-ui::workflow.save-progress` for the visible control. The host owns the save target, validation, recovery, and authorization. |
| Printing | `x-tg-ui::print.layout` for a standalone document, and `x-tg-ui::print.header` for labeled metadata and notes. Supply the document's table or other content yourself. |

The shell initializes field feedback and summaries, notices, the mobile drawer, the shared confirmation dialog, and save shortcuts. For a working example of opt-in tabs, quantity navigation, and unsaved-change protection, see [the workflow demo entry](resources/js/workflow-demo.js). For custom click handling on ordinary tables, see [the optional sorter](resources/js/sortable-table.js). It is intended for one ungrouped table body.

When reusing optional JavaScript from the package in a host Vite build, import the needed module from `packages/tg-ui/resources/js/`. Keep the published shell entry as the common initializer. Initialize unsaved-change guards after the shell entry has run so the shared dialog is available.
