import 'package:flutter/foundation.dart';

/// "Open this exact record", handed from a notification to the module that
/// owns the record.
///
/// Bar, 2026-10-12 (via Jose): tapping a notification must open "the exact
/// thing" it is about — "a new email notification should open that email".
/// The server names the record on every notification (`meta.record`: a type
/// and an id, plus the mailbox for an email); this carries it to the screen.
///
/// ── Why a notifier, not a constructor argument on every screen ───
///
/// A dozen modules own their own screens, built by the shell from one table.
/// Threading a parameter through each constructor would mean editing every
/// owner's file at once to deliver one value. Instead the bell PUTS the link
/// here and switches module; the owning screen TAKES it — when it builds, and
/// whenever a new one arrives while it is already open. A screen that has not
/// learned to take one simply leaves it, and the person lands on the module's
/// home, which is exactly what happened before; nothing breaks while each
/// owner adopts it.
class DeepLink {
  const DeepLink({
    required this.module,
    required this.type,
    required this.id,
    this.mailbox,
    this.date,
    this.update,
    this.label,
    this.params = const {},
  });

  /// A `tab` link's other values, e.g. `from`/`to` (YYYY-MM-DD) and filters:
  /// what Ez AI asked the screen to show (Jose 12-02). A screen that has not
  /// learned one ignores it.
  final Map<String, String> params;

  /// For a `tab` link (a phone bottom-bar slot, design 208): the tab's label,
  /// for a screen whose tabs are keyed by their words.
  final String? label;

  /// For a `task` mention or reply: the update to scroll into view.
  final String? update;

  /// The module key that should open it, e.g. `email`.
  final String module;

  /// What kind of record, e.g. `email_message`, `call`,
  /// `time_clock_correction_request`, `field_alert`, `automation`.
  final String type;

  final String id;

  /// For an `email_message`: the address of the mailbox it arrived in.
  final String? mailbox;

  /// For a `time_clock_day_approval`: the day it is about, `YYYY-MM-DD`.
  final String? date;

  @override
  String toString() => 'DeepLink($module, $type, $id)';
}

class DeepLinks {
  DeepLinks._();

  /// The link waiting to be opened, or null. Listen to it to hear new ones
  /// while a screen is already showing.
  static final ValueNotifier<DeepLink?> pending = ValueNotifier<DeepLink?>(
    null,
  );

  /// Hand a link to whichever screen owns [link.module].
  static void open(DeepLink link) => pending.value = link;

  /// A module the shell should switch to (a dashboard card was clicked).
  /// The shell listens and clears it.
  static final ValueNotifier<String?> module = ValueNotifier<String?>(null);

  static void openModule(String key) => module.value = key;

  /// A child module opened by its own key (an old `/fleet_management` link):
  /// the shell shows the parent, and the parent selects this chip and clears
  /// it. Null when nothing asked for a particular chip.
  static final ValueNotifier<String?> childTab = ValueNotifier<String?>(null);

  /// Where inside Fleet a figure lands (Inventory › General's Fleet row):
  /// `assignments`, `service`, or `vehicles:insurance_expiring`. FleetScreen
  /// takes it and clears it.
  static final ValueNotifier<String?> fleetTarget = ValueNotifier<String?>(
    null,
  );

  /// The pending link for [module], consumed — or null when the waiting link
  /// belongs to another module (it stays for that one) or there is none.
  ///
  /// Consuming matters: a screen rebuilt later must not open the same record
  /// a second time, behind the person's back.
  static DeepLink? take(String module) {
    final link = pending.value;
    if (link == null || link.module != module) return null;
    pending.value = null;
    return link;
  }

  /// A web address that names a record, or null. `/scheduling/overbooking?
  /// date=Y-m-d` is the link in the day-before under-filled email
  /// (SchedulingWarnUnderfilled): Scheduling › Re-Scheduling › Rescheduling
  /// Availability on that day. The path stays as sent in old emails. Takes the URI so a test can hand it one.
  static const _records = {
    'jobs': 'job',
    'leads': 'lead',
    'customers': 'customer',
    'tasks': 'task',
  };

  /// Jose 11-24: an EzBizi address in a cell ("https://app.ezbizi.com/app/#/
  /// customer_experience/complaints/{id}") opens here, not in a browser tab.
  /// The place inside the app it names, as a path, or null for any other
  /// address.
  static String? appPath(String url) {
    final uri = Uri.tryParse(url.trim());
    // A web address with a host, nothing else: on a native build Uri.base has
    // no host, so `mailto:` and `tel:` (host '') matched the check below and
    // were opened as paths inside the app.
    if (uri == null ||
        !(uri.scheme == 'http' || uri.scheme == 'https') ||
        uri.host.isEmpty) {
      return null;
    }
    final host = uri.host.toLowerCase();
    if (host != 'app.ezbizi.com' && host != Uri.base.host.toLowerCase()) {
      return null;
    }
    final inner = uri.fragment.startsWith('/')
        ? uri.fragment
        : uri.path.replaceFirst(RegExp(r'^/app(?=/|$)'), '');
    final path = inner.isEmpty ? '/' : inner;
    return path == '/' ? null : path;
  }

  /// Opens [path] (from [appPath]): its record when it names one, else its
  /// module.
  static void openPath(String path) {
    final uri = Uri.parse(path);
    final link = fromUri(uri);
    final module =
        link?.module ??
        uri.pathSegments.firstWhere((s) => s.isNotEmpty, orElse: () => '');
    if (link != null) open(link);
    if (module.isNotEmpty) openModule(module);
  }

  static DeepLink? fromUri(Uri uri) {
    final segments = uri.pathSegments.where((s) => s.isNotEmpty).toList();
    // /customer_experience/complaints/{id}: the Reviews & Complaints board's links.
    if (segments.length == 3 &&
        segments[0] == 'customer_experience' &&
        segments[1] == 'complaints') {
      return DeepLink(
        module: 'customer_experience',
        type: 'complaint',
        id: segments[2],
      );
    }
    // /jobs/{id}, /leads/{id}, /customers/{id}: one record, opened in its
    // module's panel (monday port, 2026-11-09).
    if (segments.length == 2 && _records.containsKey(segments[0])) {
      return DeepLink(
        module: segments[0],
        type: _records[segments[0]]!,
        id: segments[1],
      );
    }
    // /hr?tab=records: one of a module's tabs, as "Open in new window" opens
    // it (AppWindow.pathFor), taken the way a bottom-bar slot's link is.
    final tab = uri.queryParameters['tab'];
    if (segments.length == 1 && tab != null && tab.isNotEmpty) {
      return DeepLink(
        module: segments[0],
        type: 'tab',
        id: tab,
        label: uri.queryParameters['label'],
        params: {
          for (final e in uri.queryParameters.entries)
            if (e.key != 'tab' && e.key != 'label') e.key: e.value,
        },
      );
    }
    // /jobs?search=…&status=…: Ez AI asking a list to open narrowed (Jose
    // 12-02). A screen that has not learned a value ignores it.
    if (segments.length == 1 && uri.queryParameters.isNotEmpty) {
      return DeepLink(
        module: segments[0],
        type: 'filter',
        id: '',
        params: uri.queryParameters,
      );
    }
    if (segments.length != 2 ||
        segments[0] != 'scheduling' ||
        segments[1] != 'overbooking') {
      return null;
    }
    final date = uri.queryParameters['date'];
    final valid = date != null && RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(date);

    return DeepLink(
      module: 'scheduling',
      type: 'booked_vs_available',
      id: valid ? date : '',
      date: valid ? date : null,
    );
  }
}
