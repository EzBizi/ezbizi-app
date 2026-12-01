# Fleet → Inventory › Fleet: everything that moves

Jose 2026-12-01: "Merge Fleet Management and Inventory as well, so just move the stuff from
Fleet Management into Inventory as a sub tab". Inventory owns the merge; UI-UX draws it.
Written by Fleet from `main` on 2026-12-01 (measured by grep, not recalled).

## Client screens (move as a unit; nothing in them assumes a top-level module)

- `client/lib/screens/fleet_screen.dart`: the module screen (General + Vehicles tabs, state
  chips, list/detail split). Takes `api` + `session`; drop it in as the Inventory › Fleet
  child. Its own two tabs become third-level tabs (General, Vehicles) or a toggle; UI-UX decides.
- `client/lib/screens/fleet/`: `fleet_general.dart`, `vehicle_list.dart`, `vehicle_pane.dart`,
  `add_vehicle_pane.dart`, `vehicle_card.dart` (helpers), plus the cards `vehicle_identity_card`,
  `vehicle_assignment_card`, `vehicle_ownership_card`, `vehicle_insurance_card`,
  `vehicle_service_card`, `vehicle_payments_card`, `vehicle_photos_card`, `vehicle_papers`.
  These need no change to live under Inventory.

## Client registries that name `fleet_management`

- `client/lib/core/module_screens.dart:143`: the ModuleScreen entry. Remove it, add a sub-tab under inventory.
- `client/lib/core/sidebar_order.dart:117`: drop `fleet_management` from the sidebar.
- `client/lib/core/dashboard_panels.dart:37`: icon for the Fleet glance (the glance can stay; see below).
- `client/lib/core/ui_strings.dart:65`: `module.fleet_management.subtitle`.
- `client/lib/core/tab_tours.dart:747` (`fleet_management` tour) and
  `client/lib/core/tours/operations_tours.dart:125` (`fleet_management/Vehicles`): re-key them to the
  Inventory sub-tab path. The anchors (`tour-fleet_management-*`, `fleet-general-*`, `fleet-list`)
  live in the Fleet widgets and can keep their names.
- `client/lib/screens/inventory/add_location_pane.dart:47` already reads `fleet_management.view`.
- Tests that pin the tab registry or fixture (see memory: "A tab label change regenerates the fixture")
  plus `client/test/fleet_screen_test.dart` (37 tests; it pumps FleetScreen directly, so it keeps passing).

## Server

- Module: `app/Providers/ModuleServiceProvider.php:2536` (`key: 'fleet_management'`). Either keep
  the module key as a child of Inventory, or fold its tabs into Inventory's TabDefinitions. **Keep the
  key name** if you can: it is in permissions, roles in production, reports and the change feed.
- Permission keys (granted on production roles; renaming means a migration of role grants):
  `fleet_management.view`, `.general.view`, `.vehicles.view`, `.create`, `.edit`, `.delete`,
  `.assign`, `.financials`. Read by `VehiclePolicy`, `VehiclePaymentPolicy`, `FleetSummaryController`
  (route middleware `permission:fleet_management.general.view`, routes/api.php:1226),
  `VehicleAssignmentsController`, `VehicleFinancials`.
- Routes: `/api/v1/vehicles*` (routes/api.php:1223-1235, 1403). Paths need not move.
- Dashboard: `app/Support/Dashboard/Glances/FleetGlance.php`, `GlanceRegistry.php`,
  `DashboardTemplates.php:45,71` (key `fleet_management`). The glance can stay as its own box.
- Live updates: `app/Support/Live/ChangeFeed.php:46` (`vehicles` → `fleet_management.view`).
- Reports: `app/Support/Reports/ReportMap.php:308-309` (module + permission).
- Settings: `fleet.soon_days`, `fleet.soon_miles` in SettingRegistry › Operations › Fleet section.
- Notifications: `NotificationDispatcher` sends vehicle notifications by record company/branch;
  no module key in it.

## Automation triggers and actions (keys must not change; saved rules reference them)

Triggers: `vehicle.created`, `vehicle.updated`, `vehicle.status_changed`, `vehicle.assigned`,
`vehicle.unassigned`, `vehicle.ownership_started`, `vehicle.insurance_started`,
`vehicle.insurance_expiring`, `vehicle.service_logged`, `vehicle.service_due`,
`vehicle.payment_recorded`, `vehicle.updated_by_automation`.
Actions: `vehicle.assign_to_user`, `vehicle.unassign`, `vehicle.change_status`, `vehicle.update_field`.
Only their *group label* in the automation picker might say "Fleet". Leave the keys alone.

## Deep links

- Client paths `fleet_management` and `fleet_management/Vehicles` (the tours key on them; any
  notification or glance link that opens Fleet uses the module key). Keep a redirect from
  `fleet_management/*` to the Inventory sub-tab, so old links and pinned tabs still land.
- Glance/summary list links are filter strings (`status=active`, `uninsured=1`,
  `insurance_expiring=1`, `due_soon=1`, `unassigned=1`, `ownership=owned|rented`) applied to the
  Vehicles list. They keep working if the list widget is the same.

## Help video

- `H:\Development\EzBizi-videos\fleet_management\` (main.mp4 + captions). It shows Fleet as its own
  module, so it needs re-recording once the sub-tab is live (see the "How-to video kit" memory).

## What Fleet will do

Keep `client/lib/screens/fleet/*` and the vehicle API working unchanged inside the sub-tab, and
answer any question about it. Send me the SHA that mounts FleetScreen under Inventory and I will
run fleet_screen_test plus a check of every card there.
