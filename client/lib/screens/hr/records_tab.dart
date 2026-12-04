import '../../widgets/formatted_notes.dart';
import '../../widgets/work_schedule_card.dart';
import '../../widgets/list_search.dart';
import 'dart:async';

import 'package:flutter/material.dart';
import '../../core/role_label.dart';
import 'package:flutter/services.dart';

import '../../core/api_client.dart';
import '../../core/live_changes.dart';
import '../../core/contracts.dart';
import '../../core/deep_links.dart';
import '../../core/files.dart';
import '../../core/hr.dart';
import '../../core/onboarding.dart';
import '../../core/phone_numbers.dart';
import '../../core/session.dart';
import '../../core/theme.dart';
import '../../core/timestamps.dart';
import '../../core/ui_strings.dart';
import '../../widgets/address_fields.dart';
import '../../widgets/async_body.dart';
import '../../widgets/copy_button.dart';
import '../phone/call_tab.dart';
import '../../widgets/calendar_day_field.dart';
import '../../widgets/error_note.dart';
import '../../widgets/load_more.dart';
import '../../widgets/logo_cropper.dart';
import '../../widgets/not_filled_in.dart';
import '../../widgets/search_picker.dart';
import '../../widgets/side_panel.dart';
import '../../widgets/tab_bar_like.dart';
import '../../widgets/tag.dart';
import '../../widgets/user_avatar.dart';
import '../../widgets/work_schedule_panel.dart';
import 'onboarding_form.dart';
import 'hr_tasks_card.dart';
import 'request_change_pane.dart';
import 'training_card.dart';

/// The people (HR plan, "Records") — everybody on the left, one person's whole
/// record on the right, and editable.
///
/// Jose, 2026-09-24: "i'd like the users to be on a left side bar and clicking
/// on them brings out all the information, which can be edited." His pick from
/// docs/previews/hr-records-person-layouts.html is desktop 2 — the record has
/// its own row of section tabs, one section edited at a time. The phone gets 5,
/// the same sections as chips, because a sidebar does not fit on a phone.
///
/// ── What changed about editing, and what did not ────────────────────
///
/// This tab used to change two things and refuse a third: role and whether the
/// account works, never their name, phone or date of birth, on the plan's
/// one-home rule. Jose reversed the refusal. The rule survives because HR
/// writes the SAME columns Your account does — see HrPeopleController::update —
/// so there is still one home with two doors, not a copy that drifts.
///
/// Three things stay read-only, and each says why where it is drawn: email
/// (they sign in with it), what onboarding collected (it is what they signed),
/// and paid time off (the organization's policy decides it).
///
/// ── Nothing opens until somebody is chosen ─────────────────────────
///
/// On a wide screen the right-hand side starts empty rather than opening the
/// first person. Opening a record is an audited read of somebody's personal
/// details (HrPeopleController::show), and a log saying the administrator read
/// Bea's date of birth because she happened to be first alphabetically would
/// be a false entry in a record that exists to be believed.
///
/// Deactivated people are on the list on purpose. §5's rule is that deactivate
/// is not delete and the record survives, so a list that hid them would be a
/// list of current staff pretending to be a list of staff. There is no delete,
/// and its absence is a decision: payroll, the audit trail (§10) and every job
/// somebody ever ran point at this row.
class RecordsTab extends StatefulWidget {
  const RecordsTab({
    super.key,
    required this.api,
    required this.session,
    this.link,
  });

  final ApiClient api;
  final Session session;

  /// A person to open (`DeepLink` type `person`, id = their user id).
  final DeepLink? link;

  /// The open record's own section strip, for a test to find by NAME. Found
  /// by position (`.last`) it would silently re-aim the day any other strip
  /// is drawn below it, and keep passing against the wrong one.
  static const sectionsKey = _RecordsTabState.sectionsKey;

  /// The role filter above the list.
  static const roleFilterKey = Key('hr.records.role');
  static const placeFilterKey = Key('hr.records.place');

  @override
  State<RecordsTab> createState() => _RecordsTabState();
}

enum _Showing { everyone, active, deactivated }

class _RecordsTabState extends State<RecordsTab> {
  /// The open record's section strip. Public through [RecordsTab.sectionsKey].
  static const sectionsKey = Key('hr.record.sections');

  bool _loading = true;
  String? _error;

  /// Which load owns the screen, so a slow first page cannot land on top of
  /// the search somebody typed after it.
  int _request = 0;

  bool _fetching = false;

  List<Map<String, dynamic>> _people = const [];
  int _total = 0;
  int _page = 1;
  int _lastPage = 1;
  String? _pageError;

  String _search = '';
  Timer? _searchDelay;
  _Showing _showing = _Showing.everyone;

  /// One role, or every role when null (Jose, 2026-10-01). Asked of the
  /// server, because the list arrives a page at a time.
  String? _roleId;

  /// One company with everything under it, or one franchise, or everywhere
  /// when null (Jose, 2026-10-01: "adding division by company too aside from
  /// role"): `company:<id>` or `franchise:<id>`. Asked of the server too.
  String? _place;

  /// Who is missing a start date or a contract (Jose, 2026-11-03: Eve fills
  /// the gaps by hand). One at a time: the server takes one `missing` value.
  String? _missing;

  /// What a role may be changed TO, and which of those this person may hand
  /// out. The same answer the invite form uses, from the same endpoint: §4's
  /// escalation bound is one rule and it should have one source.
  AssignmentOptions _options = AssignmentOptions.none;

  /// Why nobody's role can be changed, when it cannot.
  String? _cannotChangeRole;

  /// Whose record is open.
  String? _selected;

  /// The list's width, dragged by its edge (Jose, 2026-09-29: "I want to be
  /// able to resize the sidebar"), kept as a preference so it is where it
  /// was left after leaving the tab or closing the app.
  late double _listWidth = widget.session.me?.hrRecordsListWidth ?? 300;

  /// Which onboarding of theirs is being read, full page. Replaces the record
  /// rather than opening beside it: a page of collected answers is not a pane.
  String? _reading;

  DisplayFormats get _formats =>
      widget.session.me?.display ?? DisplayFormats.fallback;

  @override
  void initState() {
    super.initState();
    _selected = widget.link?.id;
    _load();
    // A person hired, edited or switched off elsewhere: page one re-read
    // quietly; the open record keeps what is being typed.
    _live = LiveChanges.of(widget.api).subscribe({'people'}, (_) {
      if (_page == 1 && !_fetching) return _load(quiet: true);
    }, active: LiveChanges.visible(this));
  }

  LiveSubscription? _live;

  @override
  void didUpdateWidget(RecordsTab old) {
    super.didUpdateWidget(old);
    if (widget.link != null && !identical(widget.link, old.link)) {
      setState(() {
        _selected = widget.link!.id;
        _reading = null;
      });
    }
  }

  @override
  void dispose() {
    _live?.cancel();
    _searchDelay?.cancel();
    super.dispose();
  }

  /// The companies and franchises this person can see, each named by its
  /// company ("A-1 Chimney › Ohio"), in that order.
  List<SearchOption<String>> get _places {
    final me = widget.session.me;
    if (me == null) return const [];
    final companies = {for (final c in me.companies) c.id: c};
    String pathOf(String? companyId) {
      final names = <String>[];
      final seen = <String>{};
      for (
        var c = companies[companyId];
        c != null && seen.add(c.id);
        c = companies[c.parentCompanyId]
      ) {
        names.insert(0, c.name);
      }
      return names.join(' › ');
    }

    // Switched-off ones are not offered (Jose, 2026-11-10).
    final rows = [
      for (final c in me.switchableCompanies)
        SearchOption(value: 'company:${c.id}', label: pathOf(c.id)),
      for (final f in me.switchableFranchises)
        SearchOption(
          value: 'franchise:${f.id}',
          label: [
            pathOf(f.companyId),
            f.name,
          ].where((part) => part.isNotEmpty).join(' · '),
        ),
    ]..sort((a, b) => a.label.toLowerCase().compareTo(b.label.toLowerCase()));
    return rows;
  }

  /// [quiet]: a live re-read; a failure keeps the rows on screen.
  Future<void> _load({int page = 1, bool quiet = false}) async {
    if (page > 1 && _fetching) return;

    final request = ++_request;

    setState(() {
      // A spinner only when there is nothing to keep — see AsyncBody.
      _loading = page == 1 && _people.isEmpty;
      _fetching = true;
      if (!quiet) {
        _error = null;
        _pageError = null;
      }
    });

    final answers = await Future.wait([
      widget.api.get('/hr/people', {
        'page': '$page',
        if (_search.isNotEmpty) 'search': _search,
        'role_id': ?_roleId,
        if (_place?.split(':') case [final kind, final id]) '${kind}_id': id,
        'missing': ?_missing,
        // Server-side, so Inactive finds people past the first page (Jose, 2026-11-10).
        if (_showing != _Showing.everyone)
          'status': _showing == _Showing.active ? 'active' : 'inactive',
      }),
      widget.api.get('/hr/people/scope-options'),
    ]);

    if (!mounted || request != _request) return;

    final people = answers[0];
    if (quiet && !people.ok) {
      setState(() => _fetching = false);
      return;
    }
    final options = answers[1];

    setState(() {
      _loading = false;
      _fetching = false;

      if (!people.ok) {
        if (page == 1) {
          _error = people.reason;
        } else {
          _pageError = people.reason;
        }
        return;
      }

      final rows = List<Map<String, dynamic>>.from(people.data as List);
      _people = page == 1 ? rows : [..._people, ...rows];

      final meta = people.body['meta'] as Map<String, dynamic>?;
      _total = meta?['total'] as int? ?? _people.length;
      _lastPage = meta?['last_page'] as int? ?? 1;
      _page = page;

      _options = options.ok && options.data is Map
          ? AssignmentOptions.fromJson(
              Map<String, dynamic>.from(options.data as Map),
            )
          : AssignmentOptions.none;

      // The list is still worth reading without the roles; only the one control
      // that needs them goes quiet, and it says why beside itself.
      _cannotChangeRole = _whyNot(options);
    });
  }

  String? _whyNot(ApiResponse options) {
    // Somebody who may edit people but may not invite them. The one endpoint
    // that says which roles are theirs to hand out is the invite form's, so
    // there is no list to draw and the control goes quiet rather than opening
    // an empty picker.
    if (options.forbidden) {
      return 'Changing somebody’s role needs the list of roles you may hand '
          'out, and that list comes with permission to invite. Your role does '
          'not include it, so roles are read-only here.';
    }

    if (!options.ok) {
      return 'Roles could not be loaded, so nobody’s role can be changed here '
          'right now: ${options.reason}';
    }

    if (!_options.roles.any((role) => role.assignable)) {
      return 'There is no role you may hand out. A role can only be given by '
          'somebody who holds everything in it themselves.';
    }

    return null;
  }

  void _typed(String value) {
    _searchDelay?.cancel();
    _searchDelay = Timer(const Duration(milliseconds: 300), () {
      _search = value.trim();
      _load();
    });
  }

  // The server filters by status; see _load.
  List<Map<String, dynamic>> get _shown => _people;

  Map<String, dynamic>? get _selectedPerson {
    for (final person in _people) {
      if (person['id']?.toString() == _selected) return person;
    }
    return null;
  }

  @override
  Widget build(BuildContext context) {
    // The list and record stay built UNDER the onboarding page rather than
    // being swapped out for it. Swapped out, the record was rebuilt on the way
    // back: back on its first section instead of Onboarding, and a second
    // audited read of somebody's personal details that nobody asked for. The
    // Stack is there even when nothing is being read, so the tree keeps its
    // shape and Flutter keeps the record's state.
    return Stack(
      fit: StackFit.expand,
      children: [
        Offstage(offstage: _reading != null, child: _listAndRecord(context)),
        if (_reading case final id?)
          OnboardingForm(
            api: widget.api,
            onboardingId: id,
            // The onboarding carries the vocabulary its own questions are
            // written in — see Onboarding.vocabulary — so there is no catalogue
            // to fetch here.
            vocabulary: ContractVocabulary.none,
            formats: _formats,
            backLabel: 'Back to ${_selectedPerson?['name'] ?? 'their record'}',
            onBack: () => setState(() => _reading = null),
          ),
      ],
    );
  }

  Widget _listAndRecord(BuildContext context) {
    return LayoutBuilder(
      // The PANE's width, not the window's: this sits inside the HR shell, and a
      // window measurement would put a sidebar into a column too narrow for it.
      builder: (context, constraints) {
        // From 600 (design 206: the open iPhone Duo, an iPad mini).
        if (constraints.maxWidth >= 600) {
          // At least 240 for the list and 420 for the record (360 below 760),
          // whatever the window: the handle cannot squeeze either out.
          final widest =
              constraints.maxWidth - (constraints.maxWidth >= 760 ? 420 : 360);
          final width = _listWidth.clamp(240.0, widest);

          return Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              SizedBox(width: width, child: _sidebar(context)),
              // The edge is the handle, as on Leads: an 8px target drawn as
              // the 1px line. A double-click puts it back.
              MouseRegion(
                cursor: SystemMouseCursors.resizeLeftRight,
                child: GestureDetector(
                  key: const ValueKey('hr-list-edge'),
                  behavior: HitTestBehavior.opaque,
                  onHorizontalDragUpdate: (d) => setState(
                    () => _listWidth =
                        _listWidth.clamp(240.0, widest) + d.delta.dx,
                  ),
                  onHorizontalDragEnd: (_) =>
                      _keepWidth(_listWidth.clamp(240.0, widest)),
                  onDoubleTap: () => _keepWidth(300),
                  child: const SizedBox(
                    width: 8,
                    child: Center(child: VerticalDivider(width: 1)),
                  ),
                ),
              ),
              Expanded(child: _record(context, narrow: false)),
            ],
          );
        }

        return _selected == null
            ? _sidebar(context)
            : _record(context, narrow: true);
      },
    );
  }

  void _keepWidth(double width) {
    setState(() => _listWidth = width);
    widget.session.setPreference('hr.records.list_width', width.round());
  }

  // ── the list ─────────────────────────────────────────────────────

  Widget _sidebar(BuildContext context) {
    final shown = _shown;

    // The filters scroll with the list where the window is short (Android on
    // its side: they left the list -2 px) and are capped elsewhere.
    return HeaderAboveList(
      header: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Padding(
            key: const ValueKey('tour-hr-records-search'),
            padding: const EdgeInsets.fromLTRB(12, 12, 12, 8),
            child: ListSearch(hint: 'Search people', onChanged: _typed),
          ),
          Padding(
            key: const ValueKey('tour-hr-records-showing'),
            padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
            child: Wrap(
              spacing: 6,
              children: [
                for (final (value, label) in [
                  (_Showing.everyone, 'Everyone'),
                  (_Showing.active, 'Active'),
                  (_Showing.deactivated, 'Inactive'),
                ])
                  ChoiceChip(
                    label: Text(label),
                    selected: _showing == value,
                    visualDensity: VisualDensity.compact,
                    onSelected: (_) {
                      setState(() => _showing = value);
                      _load();
                    },
                  ),
              ],
            ),
          ),
          if (_options.roles.isNotEmpty)
            Padding(
              padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
              child: SearchPickerField<String>(
                key: RecordsTab.roleFilterKey,
                value: _roleId ?? '',
                label: 'Filter by role',
                border: const OutlineInputBorder(),
                options: [
                  const SearchOption(value: '', label: 'All roles'),
                  for (final role in _options.roles)
                    SearchOption(value: role.id, label: role.name),
                ],
                onChanged: (value) {
                  setState(
                    () => _roleId = (value ?? '').isEmpty ? null : value,
                  );
                  _load();
                },
              ),
            ),
          if (_places case final places when places.length > 1)
            Padding(
              padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
              child: SearchPickerField<String>(
                key: RecordsTab.placeFilterKey,
                value: _place ?? '',
                label: 'Filter by company',
                border: const OutlineInputBorder(),
                options: [
                  const SearchOption(value: '', label: 'All companies'),
                  ...places,
                ],
                onChanged: (value) {
                  setState(() => _place = (value ?? '').isEmpty ? null : value);
                  _load();
                },
              ),
            ),
          Padding(
            padding: const EdgeInsets.fromLTRB(12, 0, 12, 8),
            child: Wrap(
              spacing: 6,
              runSpacing: 6,
              children: [
                for (final (value, label) in const [
                  ('start_date', 'No start date'),
                  ('contract', 'No contract'),
                ])
                  FilterChip(
                    label: Text(label),
                    selected: _missing == value,
                    visualDensity: VisualDensity.compact,
                    onSelected: (on) {
                      setState(() => _missing = on ? value : null);
                      _load();
                    },
                  ),
              ],
            ),
          ),
          const Divider(height: 1),
        ],
      ),
      list: AsyncBody(
        key: const ValueKey('tour-hr-records-list'),
        loading: _loading,
        error: _error,
        onRetry: _load,
        child: shown.isEmpty
            ? Center(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Text(
                    _people.isEmpty && _search.isEmpty
                        ? 'Nobody here yet. Invite somebody on the '
                              'Invitations tab and they appear the moment '
                              'they accept.'
                        : 'Nobody matches.',
                    textAlign: TextAlign.center,
                  ),
                ),
              )
            : ListView.builder(
                itemCount: shown.length + (_page < _lastPage ? 1 : 0),
                itemBuilder: (context, i) => i == shown.length
                    ? Padding(
                        padding: const EdgeInsets.all(12),
                        child: LoadMore(
                          shown: _people.length,
                          total: _total,
                          busy: _fetching,
                          error: _pageError,
                          onMore: () => _load(page: _page + 1),
                        ),
                      )
                    : _row(context, shown[i]),
              ),
      ),
    );
  }

  Widget _row(BuildContext context, Map<String, dynamic> person) {
    final theme = Theme.of(context);
    final id = person['id']?.toString();
    final roleName = roleLabel(person['role']);
    final active = person['is_active'] != false;
    final missing = (person['missing'] as num?)?.toInt() ?? 0;

    return Material(
      color: id == _selected
          ? theme.colorScheme.primaryContainer.withValues(alpha: 0.45)
          : Colors.transparent,
      child: InkWell(
        onTap: () => setState(() => _selected = id),
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 10, 12, 10),
          child: Row(
            children: [
              UserAvatar(
                api: widget.api,
                userId: id ?? '',
                name: person['name'] as String? ?? '',
                radius: 17,
                hasAvatar: id != null && person['has_avatar'] == true,
                version: person['avatar_version']?.toString() ?? '',
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            person['name'] as String? ?? '',
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.titleSmall?.copyWith(
                              color: active ? null : theme.colorScheme.outline,
                            ),
                          ),
                        ),
                        // The amber boxes on their record, counted by the
                        // server (HrPeopleController::missing), as each
                        // website counts on Web Management (Jose, 2026-09-29).
                        MissingCount(
                          missing,
                          tooltip:
                              '$missing ${missing == 1 ? 'field' : 'fields'} '
                              'not filled in',
                        ),
                      ],
                    ),
                    Text(
                      [
                        person['email'] as String? ?? '',
                        _where(person),
                      ].where((part) => part.isNotEmpty).join(' · '),
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.bodySmall,
                    ),
                    const SizedBox(height: 4),
                    // Said on the row rather than only inside the record. "Who
                    // has no role" is the question this whole module exists to
                    // stop being unanswerable, so it is not something to open.
                    Wrap(
                      spacing: 4,
                      runSpacing: 4,
                      children: [
                        if (roleName is String)
                          Tag(roleName)
                        else
                          const Tag('No role', warn: true),
                        if (!active) const Tag('Inactive', warn: true),
                      ],
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  // ── the record ───────────────────────────────────────────────────

  Widget _record(BuildContext context, {required bool narrow}) {
    final id = _selected;

    if (id == null) {
      final theme = Theme.of(context);

      return Center(
        key: const ValueKey('tour-hr-records-pick'),
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(
                Icons.person_search_outlined,
                size: 40,
                color: theme.colorScheme.outline,
              ),
              const SizedBox(height: 12),
              Text(
                'Choose somebody on the left to see their whole record.',
                style: theme.textTheme.titleMedium,
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 6),
              Text(
                'Opening a record is logged, because it shows their personal '
                'details.',
                style: theme.textTheme.bodySmall,
                textAlign: TextAlign.center,
              ),
            ],
          ),
        ),
      );
    }

    return _PersonRecord(
      key: ValueKey(id),
      api: widget.api,
      session: widget.session,
      personId: id,
      options: _options,
      cannotChangeRole: _cannotChangeRole,
      formats: _formats,
      onBack: narrow ? () => setState(() => _selected = null) : null,
      onChanged: () => _load(),
      onDeleted: () {
        setState(() => _selected = null);
        _load();
      },
      onOpenOnboarding: (onboardingId) =>
          setState(() => _reading = onboardingId),
    );
  }

  /// Every place they hold an assignment. A list rather than one value,
  /// because §4 allows several, and the server has already dropped the ones the
  /// reader may not see.
  static String _where(Map<String, dynamic> person) =>
      (person['assignments'] as List<dynamic>? ?? const [])
          .whereType<Map<String, dynamic>>()
          .map((assignment) => assignment['name'] as String? ?? '')
          .where((name) => name.isNotEmpty)
          .join(' · ');
}

// ─────────────────────────────────────────────────────────────────────────────
// One person's record
// ─────────────────────────────────────────────────────────────────────────────

/// The personal boxes counted when empty, by the rule
/// HrPeopleController::missing counts the list's number by. With the start
/// date, under Employment, they are every box that number covers.
/// The personal boxes that count as not filled in when empty — the same six
/// as HrPeopleController::missing. Not middle name: most people have none, and
/// nothing can record "has none", so it would stay amber and keep the count
/// above zero for ever.
const _personalBoxes = [
  'first_name',
  'last_name',
  'phone',
  'address',
  'gender',
  'date_of_birth',
];

bool _blank(Object? value) => (value?.toString() ?? '').trim().isEmpty;

/// The sections, in the order the record's tab strip draws them.
///
/// Pay is drawn only for somebody the server sent pay to: `pay_rates` is null,
/// not an empty list, for a reader without `hr.pay.view`, so the tab is absent
/// rather than a pane that could only ever refuse. That makes the list depend
/// on the reader — which is why the record holds its section as a KEY and
/// derives the live one each build (see `_active`), the shape hr_screen.dart's
/// `_activeTab` set.
List<(String, String, IconData)> _sectionsFor(Map<String, dynamic> person) => [
  ('overview', 'Overview', Icons.dashboard_outlined),
  ('personal', 'Personal', Icons.badge_outlined),
  ('job', 'Job & pay', Icons.work_outline),
  ('timeoff', 'Time off', Icons.beach_access_outlined),
  ('documents', 'Documents', Icons.folder_outlined),
  ('onboarding', 'Onboarding', Icons.how_to_reg_outlined),
  ('performance', 'Performance', Icons.school_outlined),
  ('equipment', 'Equipment', Icons.handyman_outlined),
  ('notes', 'Notes', Icons.sticky_note_2_outlined),
  ('access', 'Access', Icons.lock_reset_outlined),
];

/// Design 217: a section is one or more of the record's parts, each after
/// its own heading (null: the section's own name says it). Pay is a part
/// only for a reader the server sent pay to (`pay_rates` is null otherwise).
const _sectionParts = <String, List<(String?, String)>>{
  'personal': [(null, 'personal'), ('Emergency contacts', 'contacts')],
  'job': [(null, 'employment'), ('Pay', 'pay'), ('Work schedule', 'work')],
  'documents': [('Certifications', 'certifications')],
  'onboarding': [(null, 'onboarding'), (null, 'tasks')],
  'performance': [('Training', 'training')],
};

class _PersonRecord extends StatefulWidget {
  const _PersonRecord({
    super.key,
    required this.api,
    required this.session,
    required this.personId,
    required this.options,
    required this.cannotChangeRole,
    required this.formats,
    required this.onChanged,
    required this.onOpenOnboarding,
    this.onDeleted,
    this.onBack,
    this.self = false,
  });

  /// My Info (design 218, Jose 12-01): the signed-in person's own record,
  /// read from /hr/me. No HR notes or Access; they edit their emergency
  /// contacts, and everything else is HR's.
  final bool self;

  final ApiClient api;
  final Session session;
  final String personId;
  final AssignmentOptions options;
  final String? cannotChangeRole;
  final DisplayFormats formats;
  final VoidCallback onChanged;
  final ValueChanged<String> onOpenOnboarding;

  /// They were deleted for good: the record closes and the list reloads.
  final VoidCallback? onDeleted;

  /// Only on a phone, where the record replaced the list.
  final VoidCallback? onBack;

  @override
  State<_PersonRecord> createState() => _PersonRecordState();
}

class _PersonRecordState extends State<_PersonRecord> {
  bool _loading = true;
  String? _error;
  Map<String, dynamic> _person = const {};
  String _section = 'overview';

  /// Bumped on every reload, so a section's draft resets to what was saved
  /// rather than keeping the text somebody typed before the save.
  int _version = 0;

  /// Everyone's reports-to (hr/ownership), for Vitals' manager and direct
  /// reports. My Info has its own manager and reports in /hr/me instead.
  List<Map<String, dynamic>> _org = const [];

  bool _busy = false;

  /// The End employment pane is open in place of the section (UI spec §2).
  bool _ending = false;

  /// My Info's Request a change is open in place of the section.
  bool _requesting = false;

  /// Somebody went into a box on this record since it was last read: a live
  /// re-read waits until they save (which reads it again) or change section.
  bool _typing = false;

  @override
  void initState() {
    super.initState();
    _reload();
    if (!widget.self) {
      widget.api.get('/hr/ownership').then((r) {
        if (!mounted || !r.ok || r.data is! Map) return;
        setState(
          () => _org = [
            for (final p in ((r.data as Map)['people'] as List? ?? const []))
              Map<String, dynamic>.from(p as Map),
          ],
        );
      });
    }
    // Live: this person changed elsewhere (HR, Work Hours, a sync) re-reads
    // in place, never over a draft.
    _live = LiveChanges.of(widget.api).subscribe({'people'}, (batch) {
      if (batch.reload || batch.changedOf('people').contains(widget.personId)) {
        if (!_loading && !_busy && !_typing) return _reload(quiet: true);
      }
    }, active: LiveChanges.visible(this));
  }

  LiveSubscription? _live;

  @override
  void dispose() {
    _live?.cancel();
    super.dispose();
  }

  /// [quiet]: a live re-read; a failure keeps the record on screen.
  Future<void> _reload({bool quiet = false}) async {
    final response = await widget.api.get(
      widget.self ? '/hr/me' : '/hr/people/${widget.personId}',
    );

    if (!mounted) return;
    if (quiet && (!response.ok || _busy || _typing)) return;

    setState(() {
      _typing = false;
      _loading = false;
      if (!response.ok) {
        _error = response.reason;
        return;
      }
      _error = null;
      _person = Map<String, dynamic>.from(response.data as Map);
      _version++;
    });
  }

  /// What UserPolicy::update asks for. Asked here rather than left to the
  /// server so nobody fills in a form the server was always going to refuse.
  String? get _noEdit => widget.self
      ? 'HR keeps this part of your record. Ask them to change it.'
      : widget.session.me?.refusal('hr.edit', 'change somebody’s record');

  /// Sends only what changed. True when it saved.
  Future<bool> _save(Map<String, dynamic> change) async {
    if (change.isEmpty) return true;

    if (change['is_active'] == false && !await _confirmDeactivate()) {
      return false;
    }

    setState(() => _busy = true);
    final response = await widget.api.patch(
      '/hr/people/${widget.personId}',
      change,
    );
    if (!mounted) return false;
    setState(() => _busy = false);

    // The rules this endpoint enforces explain themselves — switching off your
    // own account, a role that reaches further than yours, leaving the
    // organization with no administrator — so the sentence is shown, and the
    // draft is kept rather than reloaded over.
    if (!response.ok) {
      _snack(response.reason, isError: true);
      return false;
    }

    _snack('Saved.');
    await _reload();
    widget.onChanged();
    return true;
  }

  Future<bool> _confirmDeactivate() async {
    final confirmed = await showSidePanel<bool>(
      context,
      builder: (context) => SidePanel(
        title: 'Make ${_person['name']} inactive?',
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(
              backgroundColor: Theme.of(context).colorScheme.error,
            ),
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Make inactive'),
          ),
        ],
        child: const Text(
          'They cannot sign in, and their assignments stop granting anything. '
          'The record stays exactly where it is — every job they ran and every '
          'audit entry naming them still has somebody to point at — and '
          'making them active again puts them back.',
        ),
      ),
    );

    return confirmed == true && mounted;
  }

  void _snack(String message, {bool isError = false}) =>
      showFloatingSnack(context, message, isError: isError);

  @override
  Widget build(BuildContext context) {
    return AsyncBody(
      loading: _loading,
      error: _error,
      onRetry: _reload,
      // On a phone the person and the section strip scroll away with the
      // form: standing, they and the HR chrome above took 270 of 800 pixels.
      child: HeaderAboveList(
        header: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            _header(context),
            // Their unfinished onboarding, and what it still needs (Merav,
            // 2026-11-19: "Missing Information Warning").
            if ((_person['onboarding_missing'] as List?)?.isNotEmpty ?? false)
              Padding(
                key: const ValueKey('record-onboarding-missing'),
                padding: const EdgeInsets.fromLTRB(24, 0, 24, 10),
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Icon(
                      Icons.warning_amber_rounded,
                      size: 18,
                      color: StateColour.of(context).caution,
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: Text(
                        'Onboarding not finished. Missing: '
                        '${(_person['onboarding_missing'] as List).join(', ')}.',
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    ),
                  ],
                ),
              ),
            if (_busy) const LinearProgressIndicator(minHeight: 2),
          ],
        ),
        list: SingleChildScrollView(
          padding: const EdgeInsets.fromLTRB(20, 20, 20, 32),
          // Vitals beside the section where there is room (design 218 R1);
          // on a narrow record it is on Overview instead.
          child: LayoutBuilder(
            builder: (context, box) {
              final section = Align(
                alignment: Alignment.topLeft,
                child: ConstrainedBox(
                  key: const ValueKey('tour-hr-record-section'),
                  constraints: const BoxConstraints(maxWidth: 900),
                  child: Focus(
                    canRequestFocus: false,
                    skipTraversal: true,
                    onFocusChange: (has) {
                      if (has) _typing = true;
                    },
                    child: _requesting
                        ? RequestChangePane(
                            api: widget.api,
                            formats: widget.formats,
                            onDone: (_) => setState(() => _requesting = false),
                          )
                        : _ending
                        ? _EndEmploymentPane(
                            api: widget.api,
                            formats: widget.formats,
                            person: _person,
                            onDone: (saved) async {
                              setState(() => _ending = false);
                              if (saved) {
                                await _reload();
                                widget.onChanged();
                              }
                            },
                          )
                        : _body(context),
                  ),
                ),
              );
              if (box.maxWidth < 760) return section;
              return Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  SizedBox(width: 270, child: _vitals(context)),
                  const SizedBox(width: 20),
                  Expanded(child: section),
                ],
              );
            },
          ),
        ),
      ),
    );
  }

  /// "3y 3m 29d" from the start date to today (BambooHR's tenure).
  static String _tenure(DateTime from, DateTime now) {
    var y = now.year - from.year;
    var m = now.month - from.month;
    var d = now.day - from.day;
    if (d < 0) {
      m--;
      d += DateTime(now.year, now.month, 0).day;
    }
    if (m < 0) {
      y--;
      m += 12;
    }
    return '${y}y ${m}m ${d}d';
  }

  /// BambooHR's Vitals column (design 218): how to reach them, where they
  /// stand, who they report to and who reports to them.
  Widget _vitals(BuildContext context) {
    final theme = Theme.of(context);
    final started = DateTime.tryParse('${_person['started_on']}');
    final hours = switch (_person['hours_type']) {
      'full_time' => 'Full time',
      'part_time' => 'Part time',
      _ => '',
    };
    // My Info carries its own manager and reports; HR reads hr/ownership.
    final Map<String, dynamic>? boss = widget.self
        ? (_person['manager'] is Map
              ? Map<String, dynamic>.from(_person['manager'] as Map)
              : null)
        : _org
              .where(
                (p) =>
                    p['id'] ==
                    (_person['reports_to_user_id'] ??
                        _org
                            .where((o) => o['id'] == widget.personId)
                            .firstOrNull?['reports_to_user_id']),
              )
              .firstOrNull;
    final reports = widget.self
        ? [
            for (final r in (_person['direct_reports'] as List? ?? const []))
              if (r is Map) Map<String, dynamic>.from(r),
          ]
        : [
            for (final p in _org)
              if (p['reports_to_user_id'] == widget.personId) p,
          ];
    final label = theme.textTheme.labelSmall?.copyWith(
      fontWeight: FontWeight.w700,
      color: theme.colorScheme.onSurfaceVariant,
    );

    Widget fact(
      IconData icon,
      String title,
      String value, {
      bool copy = false,
    }) => value.trim().isEmpty
        ? const SizedBox.shrink()
        : Padding(
            padding: const EdgeInsets.symmetric(vertical: 6),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Icon(icon, size: 18, color: theme.colorScheme.primary),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(title, style: label),
                      Text(value, style: theme.textTheme.bodyMedium),
                    ],
                  ),
                ),
                if (copy) CopyButton(value, what: title.toLowerCase()),
              ],
            ),
          );

    Widget person(Map<String, dynamic> p) => ListTile(
      key: ValueKey('vitals-person-${p['id']}'),
      contentPadding: EdgeInsets.zero,
      dense: true,
      leading: UserAvatar(
        api: widget.api,
        userId: '${p['id']}',
        name: '${p['name']}',
        radius: 16,
        hasAvatar: p['has_avatar'] == true,
        version: '',
      ),
      title: Text('${p['name']}'),
      subtitle: switch (roleLabel(p['role'])) {
        final String role => Text(role),
        _ => null,
      },
      onTap: widget.self
          ? null
          : () => DeepLinks.open(
              DeepLink(module: 'hr', type: 'person', id: '${p['id']}'),
            ),
    );

    return Card(
      key: const ValueKey('hr-vitals'),
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(18, 16, 18, 12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              'Vitals',
              style: theme.textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w700,
              ),
            ),
            const SizedBox(height: 6),
            fact(
              Icons.phone_iphone_outlined,
              'Mobile',
              formatPhoneNumber(_person['phone'] as String?),
              copy: true,
            ),
            fact(
              Icons.mail_outline,
              'Email',
              (_person['email'] as String?) ?? '',
              copy: true,
            ),
            fact(Icons.schedule_outlined, 'Hours', hours),
            fact(
              Icons.event_outlined,
              'Hired',
              started == null
                  ? ''
                  : '${widget.formats.formatDate(started)} · '
                        '${_tenure(started, DateTime.now())}',
            ),
            fact(Icons.flag_outlined, 'Stage', _stage),
            fact(
              Icons.place_outlined,
              'Works at',
              _RecordsTabState._where(_person),
            ),
            if (boss != null) ...[
              const Divider(height: 20),
              Text('Reports to', style: label),
              person(boss),
            ],
            if (reports.isNotEmpty) ...[
              const Divider(height: 20),
              Text('Direct reports · ${reports.length}', style: label),
              for (final r in reports) person(r),
            ],
            if (!widget.self &&
                (widget.session.me?.permissions.contains('hr.org_chart.view') ??
                    false)) ...[
              const Divider(height: 20),
              TextButton.icon(
                key: const ValueKey('hr-vitals-org-chart'),
                onPressed: () => DeepLinks.open(
                  const DeepLink(module: 'hr', type: 'tab', id: 'org_chart'),
                ),
                icon: const Icon(Icons.account_tree_outlined),
                label: const Text('View in org chart'),
              ),
            ],
          ],
        ),
      ),
    );
  }

  /// The empty boxes in one section of the saved record, for its tab, so the
  /// number on the list can be found.
  int _emptyIn(String section) => [
    for (final p in _sectionParts[section] ?? [(null, section)])
      _emptyPart(p.$2),
  ].fold(0, (a, b) => a + b);

  int _emptyPart(String section) => switch (section) {
    'personal' => _personalBoxes.where((key) => _blank(_person[key])).length,
    'employment' => _blank(_person['started_on']) ? 1 : 0,
    // The lists that count when empty, by HrPeopleController::index's rule.
    // Pay is null for a reader without pay, and then there is no Pay tab.
    'contacts' => _isEmptyList(_person['emergency_contacts']) ? 1 : 0,
    'pay' => _isEmptyList(_person['pay_rates']) ? 1 : 0,
    'work' => _person['work_schedule'] == null ? 1 : 0,
    _ => 0,
  };

  static bool _isEmptyList(Object? value) => value is List && value.isEmpty;

  /// Change photo: a SidePanel to upload or remove, then the record reloads
  /// for the new avatar_version.
  Future<void> _changePhoto() async {
    final changed = await showSidePanel<bool>(
      context,
      builder: (_) => _PhotoPanel(
        self: widget.self,
        api: widget.api,
        personId: widget.personId,
        name: _person['name'] as String? ?? '',
        hasAvatar: _person['has_avatar'] == true,
        version: _person['avatar_version']?.toString() ?? '',
      ),
    );
    if (changed == true && mounted) {
      await _reload();
      widget.onChanged();
    }
  }

  /// Where they are in their time here (design 217, the stage bar). Leaving
  /// is a last day still ahead (End employment, BambooHR #2).
  String get _stage => _person['is_active'] == false
      ? 'Former'
      : _person['ending'] != null
      ? 'Leaving'
      : ((_person['onboarding_missing'] as List?)?.isNotEmpty ?? false)
      ? 'Onboarding'
      : 'Active';

  Future<void> _withdrawEnding() async {
    final response = await widget.api.delete(
      '/hr/people/${widget.personId}/end-employment',
    );
    if (!mounted) return;
    if (!response.ok) return _snack(response.reason, isError: true);
    await _reload();
    widget.onChanged();
  }

  void _goTo(String section) => setState(() {
    _section = section;
    _typing = false;
  });

  /// Lead header A (Jose 2026-11-17, "this is how stuff should be all around
  /// the app"): one identity row, then the stage said once as a bar.
  /// Design 218 R1 (Jose 12-01, BambooHR's My Info): a band with the large
  /// photo, the name, header A's one row of actions and the section tabs
  /// inside it. The stage is said once, in Vitals.
  Widget _header(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final ink = scheme.onPrimaryContainer;
    final roleName = roleLabel(_person['role']);
    final where = _RecordsTabState._where(_person);
    final name = _person['name'] as String? ?? '';
    final phone = (_person['phone'] as String?)?.trim() ?? '';
    final stage = _stage;
    final narrow = MediaQuery.sizeOf(context).width < 600;

    final identity = Row(
      children: [
        if (widget.onBack != null)
          IconButton(
            tooltip: 'All people',
            color: ink,
            icon: const Icon(Icons.arrow_back),
            onPressed: widget.onBack,
          ),
        // Their photo, which HR can set (design 186, Jose 2026-11-06).
        Tooltip(
          message: _noEdit == null || widget.self ? 'Change photo' : '',
          child: InkWell(
            key: const ValueKey('hr-photo'),
            customBorder: const CircleBorder(),
            onTap: _noEdit == null || widget.self ? _changePhoto : null,
            child: Container(
              padding: const EdgeInsets.all(3),
              decoration: BoxDecoration(
                shape: BoxShape.circle,
                color: scheme.surface,
              ),
              child: UserAvatar(
                api: widget.api,
                userId: widget.personId,
                name: name,
                radius: narrow ? 26 : 38,
                hasAvatar: _person['has_avatar'] == true,
                version: _person['avatar_version']?.toString() ?? '',
              ),
            ),
          ),
        ),
        const SizedBox(width: 16),
        Flexible(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Row(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Flexible(
                    child: Text(
                      name,
                      style:
                          (narrow
                                  ? theme.textTheme.titleLarge
                                  : theme.textTheme.headlineSmall)
                              ?.copyWith(
                                color: ink,
                                fontWeight: FontWeight.w800,
                              ),
                      overflow: TextOverflow.ellipsis,
                    ),
                  ),
                  CopyButton(name, what: 'name'),
                ],
              ),
              Text(
                [
                  if (roleName is String) roleName else 'No role',
                  if (where.isNotEmpty) where,
                ].join(' · '),
                style: theme.textTheme.bodyMedium?.copyWith(color: ink),
                overflow: TextOverflow.ellipsis,
              ),
            ],
          ),
        ),
        const SizedBox(width: 10),
        Tag(
          stage,
          key: const ValueKey('hr-record-stage'),
          warn: stage != 'Active',
        ),
      ],
    );

    final big = FilledButton.styleFrom(
      minimumSize: const Size(0, 44),
      padding: const EdgeInsets.symmetric(horizontal: 20),
    );
    final bigOutline = OutlinedButton.styleFrom(
      minimumSize: const Size(0, 44),
      padding: const EdgeInsets.symmetric(horizontal: 18),
      foregroundColor: ink,
      side: BorderSide(color: ink.withValues(alpha: 0.5)),
    );
    final actions = widget.self
        // What they cannot edit themselves goes for approval (spec #7).
        ? FilledButton.icon(
            key: const ValueKey('hr-record-request-change'),
            style: big,
            onPressed: () => setState(() {
              _requesting = true;
              _typing = false;
            }),
            icon: const Icon(Icons.edit_note_outlined),
            label: const Text('Request a change'),
          )
        : Wrap(
            spacing: 10,
            runSpacing: 10,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              if (phone.isNotEmpty && widget.session.me != null)
                OutlinedButton.icon(
                  key: const ValueKey('hr-record-call'),
                  style: bigOutline,
                  onPressed: () => showSidePanel<void>(
                    context,
                    builder: (_) => SidePanel(
                      title: 'Call',
                      subtitle: phone,
                      scrollable: false,
                      child: CallTab(
                        api: widget.api,
                        session: widget.session,
                        initialNumber: phone,
                      ),
                    ),
                  ),
                  icon: const Icon(Icons.call_outlined),
                  label: const Text('Call'),
                ),
              if (stage == 'Onboarding')
                FilledButton.icon(
                  key: const ValueKey('hr-record-primary'),
                  style: big,
                  onPressed: () => _goTo('onboarding'),
                  icon: const Icon(Icons.how_to_reg_outlined),
                  label: const Text('Finish onboarding'),
                ),
              if (stage == 'Active' && _noEdit == null)
                FilledButton.icon(
                  key: const ValueKey('hr-record-primary'),
                  style: big,
                  onPressed: () => setState(() => _ending = true),
                  icon: const Icon(Icons.logout),
                  label: const Text('End employment'),
                ),
              if (stage == 'Former' && _noEdit == null)
                FilledButton.icon(
                  key: const ValueKey('hr-record-primary'),
                  style: big,
                  onPressed: () => _save({'is_active': true}),
                  icon: const Icon(Icons.person_add_alt),
                  label: const Text('Rehire'),
                ),
              PopupMenuButton<String>(
                key: const ValueKey('hr-record-more'),
                tooltip: 'More',
                iconColor: ink,
                icon: const Icon(Icons.more_horiz),
                onSelected: (v) => switch (v) {
                  'photo' => _changePhoto(),
                  'end' => setState(() => _ending = true),
                  'inactive' => _save({'is_active': false}),
                  'withdraw' => _withdrawEnding(),
                  _ => _goTo(v),
                },
                itemBuilder: (_) => [
                  if (_noEdit == null)
                    const PopupMenuItem(
                      value: 'photo',
                      child: Text('Change photo'),
                    ),
                  const PopupMenuItem(
                    value: 'access',
                    child: Text('Sign-in, password and access'),
                  ),
                  const PopupMenuItem(value: 'notes', child: Text('Notes')),
                  if (_noEdit == null &&
                      stage != 'Former' &&
                      stage != 'Leaving')
                    const PopupMenuItem(
                      value: 'end',
                      child: Text('End employment'),
                    ),
                  if (_noEdit == null && stage == 'Leaving')
                    const PopupMenuItem(
                      value: 'withdraw',
                      child: Text('Withdraw the last day'),
                    ),
                  if (_noEdit == null && stage != 'Former')
                    const PopupMenuItem(
                      value: 'inactive',
                      child: Text('Make inactive'),
                    ),
                ],
              ),
            ],
          );

    return Container(
      key: const ValueKey('tour-hr-record-header'),
      decoration: BoxDecoration(
        gradient: LinearGradient(
          colors: [scheme.primaryContainer, scheme.secondaryContainer],
        ),
      ),
      padding: EdgeInsets.fromLTRB(widget.onBack == null ? 24 : 8, 20, 24, 0),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          if (narrow) ...[
            identity,
            const SizedBox(height: 12),
            actions,
          ] else
            Row(
              children: [
                Expanded(child: identity),
                const SizedBox(width: 16),
                actions,
              ],
            ),
          const SizedBox(height: 14),
          TabBarLike(
            level: TabLevel.secondary,
            // Keyed so a test can name THIS strip. The HR screen draws its
            // own module chips above it, and "Onboarding" is on both.
            key: _RecordsTabState.sectionsKey,
            labels: [for (final s in _shown) (s.$2, s.$3)],
            missing: [for (final s in _shown) _emptyIn(s.$1)],
            selected: _shown.indexWhere((s) => s.$1 == _active),
            onSelected: (i) => setState(() {
              _section = _shown[i].$1;
              _typing = false;
              _ending = false;
              _requesting = false;
            }),
          ),
        ],
      ),
    );
  }

  /// What matters on the left, the facts on the right (Lead header A's
  /// "What they asked" + facts grid).
  Widget _overview(BuildContext context) {
    final theme = Theme.of(context);
    final missing = [
      for (final m in (_person['onboarding_missing'] as List? ?? const []))
        '$m',
    ];
    final warnDays = (_person['certification_warn_days'] as num?) ?? 60;
    final today = DateTime.now();
    final expiring = [
      for (final c in _rows('certifications'))
        if (DateTime.tryParse('${c['expires_on']}') case final at?)
          if (at.difference(today).inDays <= warnDays) (c, at),
    ];
    final todo = Card(
      key: const ValueKey('hr-overview-todo'),
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('What needs doing', style: theme.textTheme.titleMedium),
            const SizedBox(height: 8),
            if (missing.isNotEmpty)
              _todoLine(
                context,
                const Tag('Missing', warn: true),
                missing.join(', '),
                () => _goTo('personal'),
              ),
            for (final (c, at) in expiring)
              _todoLine(
                context,
                Tag(
                  at.isBefore(today) ? 'Expired' : 'Expiring',
                  warn: !at.isBefore(today),
                  bad: at.isBefore(today),
                ),
                '${c['name'] ?? c['type'] ?? 'Certification'} · '
                '${widget.formats.formatDate(at)}',
                () => _goTo('documents'),
              ),
            HrOpenSteps(
              key: ValueKey('open-steps-$_version'),
              api: widget.api,
              personId: widget.personId,
              formats: widget.formats,
              onOpen: () => _goTo('onboarding'),
              nothingElse: missing.isEmpty && expiring.isEmpty,
            ),
          ],
        ),
      ),
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        todo,
        // Vitals sits beside the record when it is wide; here when not.
        if (MediaQuery.sizeOf(context).width < 760) ...[
          const SizedBox(height: 16),
          _vitals(context),
        ],
        // The job and who to call, at a glance (design 218).
        for (final key in const ['employment', 'contacts']) ...[
          const SizedBox(height: 16),
          _card(context, key, null, overview: true),
        ],
      ],
    );
  }

  Widget _todoLine(
    BuildContext context,
    Widget tag,
    String text,
    VoidCallback onTap,
  ) => InkWell(
    onTap: onTap,
    child: Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(
        children: [
          tag,
          const SizedBox(width: 8),
          Expanded(child: Text(text)),
        ],
      ),
    ),
  );

  List<(String, String, IconData)> get _shown => [
    for (final s in _sectionsFor(_person))
      if (!widget.self || !const {'notes', 'access'}.contains(s.$1)) s,
  ];

  /// The section being shown, derived against the list drawn THIS build. A
  /// section that has gone — Pay, after a role change removed it — falls back
  /// to the first one rather than lighting no chip over a blank pane.
  String get _active {
    final shown = _shown;

    return shown.any((s) => s.$1 == _section) ? _section : shown.first.$1;
  }

  List<Map<String, dynamic>> _rows(String key) => [
    for (final row in (_person[key] as List? ?? const []))
      if (row is Map) Map<String, dynamic>.from(row),
  ];

  Widget _body(BuildContext context) {
    if (_active == 'overview') return _overview(context);
    final parts = [
      for (final p in _sectionParts[_active] ?? [(null, _active)])
        if (p.$2 != 'pay' || _person['pay_rates'] != null) p,
    ];
    // Design 218 (Jose, BambooHR's My Info): each part is a titled card.
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final (i, (heading, key)) in parts.indexed) ...[
          if (i > 0) const SizedBox(height: 16),
          _card(context, key, heading),
        ],
      ],
    );
  }

  /// One part of the record as a titled card: an icon, a bold title, the
  /// part itself. Steps carry their own title.
  Widget _card(
    BuildContext context,
    String key,
    String? heading, {
    bool overview = false,
  }) {
    final theme = Theme.of(context);
    return Card(
      key: overview ? ValueKey('overview-$key') : _partKey(key),
      margin: EdgeInsets.zero,
      child: Padding(
        padding: MediaQuery.sizeOf(context).width < 600
            ? const EdgeInsets.fromLTRB(12, 12, 12, 14)
            : const EdgeInsets.fromLTRB(20, 16, 20, 20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (key != 'tasks') ...[
              Row(
                children: [
                  Icon(
                    _partIcon(key),
                    size: 20,
                    color: theme.colorScheme.primary,
                  ),
                  const SizedBox(width: 8),
                  Flexible(
                    child: Text(
                      heading ?? _partTitle(key),
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: 14),
            ],
            _part(context, key),
          ],
        ),
      ),
    );
  }

  static String _partTitle(String key) => switch (key) {
    'personal' => 'Basic information',
    'contacts' => 'Emergency contacts',
    'employment' => 'Employment',
    'onboarding' => 'Paperwork',
    'timeoff' => 'Time off',
    'equipment' => 'Equipment',
    'notes' => 'HR notes',
    'access' => 'Sign-in and access',
    _ => key,
  };

  static IconData _partIcon(String key) => switch (key) {
    'personal' => Icons.badge_outlined,
    'contacts' => Icons.contact_phone_outlined,
    'employment' => Icons.work_outline,
    'pay' => Icons.payments_outlined,
    'work' => Icons.schedule_outlined,
    'certifications' => Icons.workspace_premium_outlined,
    'onboarding' => Icons.how_to_reg_outlined,
    'training' => Icons.school_outlined,
    'timeoff' => Icons.beach_access_outlined,
    'equipment' => Icons.handyman_outlined,
    'notes' => Icons.sticky_note_2_outlined,
    _ => Icons.lock_reset_outlined,
  };

  /// Literal keys, so a walkthrough can point at a heading.
  static Key _partKey(String key) => switch (key) {
    'contacts' => const ValueKey('record-part-contacts'),
    'pay' => const ValueKey('record-part-pay'),
    'work' => const ValueKey('record-part-work'),
    'training' => const ValueKey('record-part-training'),
    _ => ValueKey('record-part-$key'),
  };

  Widget _part(BuildContext context, String key) => switch (key) {
    'contacts' => _DetailList(
      key: ValueKey('contacts-$_version'),
      kind: _DetailKind.contacts,
      rows: _rows('emergency_contacts'),
      personId: widget.personId,
      api: widget.api,
      formats: widget.formats,
      // Theirs to keep on My Info (can_edit from /hr/me).
      refused: widget.self ? null : _noEdit,
      self: widget.self,
      onChanged: _reload,
    ),
    'pay' => _DetailList(
      key: ValueKey('pay-$_version'),
      kind: _DetailKind.pay,
      // Which rate applies today and which stage comes next (Merav,
      // 2026-11-17), named by the server; said on the row.
      rows: [
        for (final row in _rows('pay_rates'))
          {
            ...row,
            '_when': row['id'] == _person['pay_rate_now']
                ? 'Current rate'
                : row['id'] == _person['pay_rate_next']
                ? 'Next stage'
                : null,
          },
      ],
      personId: widget.personId,
      api: widget.api,
      formats: widget.formats,
      // Its own key: somebody who keeps the people list is not thereby
      // somebody who changes what they are paid.
      refused:
          widget.session.me?.refusal('hr.pay.edit', 'change pay rates') ??
          _noEdit,
      onChanged: _reload,
    ),
    'equipment' => _DetailList(
      key: ValueKey('equipment-$_version'),
      kind: _DetailKind.equipment,
      rows: _rows('equipment'),
      personId: widget.personId,
      api: widget.api,
      formats: widget.formats,
      refused: _noEdit,
      onChanged: _reload,
    ),
    'certifications' => _DetailList(
      key: ValueKey('certifications-$_version'),
      kind: _DetailKind.certifications,
      rows: [
        for (final row in _rows('certifications'))
          {
            ...row,
            '_warn_days': (_person['certification_warn_days'] as num?) ?? 60,
          },
      ],
      personId: widget.personId,
      api: widget.api,
      formats: widget.formats,
      refused: _noEdit,
      onChanged: _reload,
    ),
    'notes' => _DetailList(
      key: ValueKey('notes-$_version'),
      kind: _DetailKind.notes,
      rows: _rows('notes'),
      personId: widget.personId,
      api: widget.api,
      formats: widget.formats,
      refused: _noEdit,
      onChanged: _reload,
    ),
    'personal' => _PersonalSection(
      key: ValueKey('personal-$_version'),
      api: widget.api,
      person: _person,
      formats: widget.formats,
      noEdit: _noEdit,
      onSave: _save,
    ),
    'employment' => _EmploymentSection(
      key: ValueKey('employment-$_version'),
      api: widget.api,
      personId: widget.personId,
      // The record changes, the section stays: re-keying it threw away
      // unsaved Employment edits (full-code audit, 2026-11-27).
      onPlaces: (record) {
        setState(() => _person = record);
        widget.onChanged();
      },
      person: _person,
      options: widget.options,
      cannotChangeRole: widget.cannotChangeRole,
      formats: widget.formats,
      noEdit: _noEdit,
      onSave: _save,
    ),
    'work' => _work(context),
    'onboarding' => _OnboardingSection(
      api: widget.api,
      person: _person,
      formats: widget.formats,
      onOpen: widget.onOpenOnboarding,
    ),
    'tasks' => HrTasksCard(
      key: ValueKey('tasks-$_version'),
      api: widget.api,
      personId: widget.personId,
      refused: _noEdit,
      formats: widget.formats,
    ),
    'timeoff' => _timeOff(context),
    'training' => TrainingCard(
      api: widget.api,
      userId: widget.personId,
      formats: widget.formats,
    ),
    _ => _access(context),
  };

  // ── Work: saved as it is changed ─────────────────────────────────

  Widget _work(BuildContext context) {
    final noEdit = _noEdit;
    final schedule = _person['work_schedule'];
    final days = schedule is Map && schedule['days'] is Map
        ? Map<String, dynamic>.from(schedule['days'] as Map)
        : null;
    final exempt = _person['lock_screen_exempt'] == true;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (noEdit != null) ...[ErrorNote(noEdit), const SizedBox(height: 12)],
        // The same card as Your account and Work Hours (design 189).
        if (schedule is Map)
          WorkScheduleCard(
            schedule: Map<String, dynamic>.from(schedule),
            canEdit: false,
            onEdit: () {},
          )
        else
          // None written: amber "Not filled in", as an empty Personal box is.
          _Field(
            label: UiStrings.t('time_clock.work_schedule'),
            empty: true,
            child: const SizedBox(),
          ),
        const SizedBox(height: 8),
        OutlinedButton.icon(
          key: const ValueKey('tour-hr-record-schedule'),
          icon: const Icon(Icons.edit_calendar_outlined),
          label: const Text('Change their schedule'),
          onPressed: noEdit == null ? () => _editSchedule(days) : null,
        ),
        const SizedBox(height: 20),
        SwitchListTile(
          key: const ValueKey('tour-hr-record-lock'),
          contentPadding: EdgeInsets.zero,
          title: Text(
            exempt
                ? UiStrings.t('time_clock.exempt_on')
                : UiStrings.t('time_clock.exempt_off'),
          ),
          subtitle: const Text(
            'When the lock screen applies, their session locks outside their '
            'schedule. Saved as soon as it is switched.',
          ),
          value: !exempt,
          onChanged: noEdit == null
              ? (applies) => _save({'lock_screen_exempt': !applies})
              : null,
        ),
      ],
    );
  }

  Future<void> _editSchedule(Map<String, dynamic>? days) async {
    final saved = await showWorkSchedulePanel(
      context,
      title:
          '${UiStrings.t('time_clock.work_schedule')} · ${_person['name'] ?? ''}',
      days: days,
      formats: widget.formats,
    );

    if (saved == null || !mounted) return;

    final response = await widget.api.patch(
      '/hr/people/${widget.personId}/schedule',
      {'days': saved},
    );
    if (!mounted) return;
    if (!response.ok) {
      _snack(response.reason, isError: true);
      return;
    }
    _snack('Saved.');
    await _reload();
  }

  // ── Time off: read only, from the organization's policy ──────────

  Widget _timeOff(BuildContext context) {
    final theme = Theme.of(context);
    final pto = _person['pto'];

    if (pto is! Map) {
      return const Text(
        'This organization has not set up paid time off. It is set under '
        'Work Hours › Settings.',
      );
    }

    final allowance = pto['allowance'] as int? ?? 0;
    final period = switch (pto['allowance_period']) {
      'week' => 'a week',
      'month' => 'a month',
      'quarter' => 'a quarter',
      _ => 'a year',
    };
    String days(num? n) {
      final v = (n ?? 0).toDouble();
      final text = v == v.roundToDouble()
          ? v.toInt().toString()
          : v.toStringAsFixed(2).replaceFirst(RegExp(r'0$'), '');
      return v == 1 ? '1 day' : '$text days';
    }

    // The first day they have one to take (Jose, 2026-11-23).
    final from = DateTime.tryParse(
      (pto['usable_from'] ?? pto['eligible_from'])?.toString() ?? '',
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          '${allowance == 1 ? '1 day' : '$allowance days'} $period',
          style: theme.textTheme.headlineMedium,
        ),
        const SizedBox(height: 8),
        Text(
          (pto['usable'] ?? pto['eligible']) == true
              ? 'They can use it now.'
              : from == null
              ? 'When they can use it depends on their start date, which is '
                    'not recorded. Add it under Employment.'
              : 'They can use it from ${widget.formats.formatDate(from)}.',
          style: theme.textTheme.bodyMedium,
        ),
        const SizedBox(height: 8),
        // Earned less what HR recorded as used (Jose, 2026-10-21).
        Text(
          pto['left'] == null
              ? 'Their balance needs their start date. Add it under Employment.'
              : '${days(pto['left'] as num?)} left of '
                    '${days(pto['total'] as num?)}, '
                    '${days(pto['used'] as num?)} used'
                    '${((pto['expired'] as num?) ?? 0) > 0 ? ' · ${days(pto['expired'] as num?)} expired' : ''}'
                    '${pto['resets_on'] == null ? '' : ' · resets ${widget.formats.formatDate(DateTime.parse(pto['resets_on'].toString()))}'}.',
          key: const Key('pto-balance'),
          style: theme.textTheme.titleMedium,
        ),
        const SizedBox(height: 12),
        Text(
          'Read only: the allowance is the organization’s policy, set under '
          'Work Hours › Settings.',
          style: theme.textTheme.bodySmall?.copyWith(
            color: theme.colorScheme.outline,
          ),
        ),
        const SizedBox(height: 20),
        _DetailList(
          key: ValueKey('pto-used-$_version'),
          kind: _DetailKind.ptoUsed,
          rows: _rows('pto_used'),
          personId: widget.personId,
          api: widget.api,
          formats: widget.formats,
          refused: _noEdit,
          onChanged: _reload,
        ),
      ],
    );
  }

  // ── Access: sign-in recovery ─────────────────────────────────────

  Widget _access(BuildContext context) {
    // Its own key, deliberately not hr.edit — see UserPolicy::resetSecurity.
    // Clearing a colleague's second factor is a bigger authority than keeping
    // their record, and the server refuses it under hr.edit alone.
    final noReset = widget.session.me?.refusal(
      'hr.security.reset',
      'reset somebody’s sign-in security',
    );
    // Never on yourself, for the reason the server gives: this endpoint is what
    // a stolen session would reach for. Your own is changed from Your account.
    final self = _person['id'] == widget.session.me?.id;
    final refused = self
        ? 'This is for somebody else. Change your own from Your account.'
        : noReset;

    Widget action(String label, IconData icon, VoidCallback run, String note) =>
        Padding(
          padding: const EdgeInsets.only(bottom: 20),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              OutlinedButton.icon(
                icon: Icon(icon),
                label: Text(label),
                onPressed: refused == null && !_busy ? run : null,
              ),
              const SizedBox(height: 6),
              Text(
                refused ?? note,
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ],
          ),
        );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        action(
          'Reset their authenticator',
          Icons.phonelink_lock_outlined,
          _resetTotp,
          'For a lost or stolen phone. They set up a new one next time they '
              'sign in.',
        ),
        action(
          'Password reset link',
          Icons.link,
          _resetLink,
          'A single-use link you hand over yourself — for somebody locked out '
              'of their mailbox too.',
        ),
        // Jose, 2026-10-20: "different than deactivation, we are missing
        // full deletion". Its own key (UserPolicy::deletePermanently).
        Builder(
          builder: (context) {
            final refusedDelete = self
                ? 'This is for somebody else. Delete your own account from '
                      'Your account.'
                : widget.session.me?.refusal(
                    'hr.delete',
                    'delete people permanently',
                  );
            return Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                OutlinedButton.icon(
                  key: const Key('delete-permanently'),
                  style: OutlinedButton.styleFrom(
                    foregroundColor: Theme.of(context).colorScheme.error,
                  ),
                  icon: const Icon(Icons.delete_forever_outlined),
                  label: const Text('Delete permanently'),
                  onPressed: refusedDelete == null && !_busy
                      ? _deletePermanently
                      : null,
                ),
                const SizedBox(height: 6),
                Text(
                  refusedDelete ??
                      'Erases them and their personal data everywhere, so '
                          'their email and phone can be used for a new account. '
                          'This cannot be undone.',
                  style: Theme.of(context).textTheme.bodySmall,
                ),
              ],
            );
          },
        ),
      ],
    );
  }

  Future<void> _deletePermanently() async {
    final deleted = await showSidePanel<bool>(
      context,
      builder: (_) => _DeletePanel(
        api: widget.api,
        personId: widget.personId,
        name: _person['name'] as String? ?? '',
      ),
    );
    if (deleted == true && mounted) widget.onDeleted?.call();
  }

  /// The lost-phone path. Confirmed first, because it signs them out of
  /// everything — a person mid-call on the desktop loses that session too.
  Future<void> _resetTotp() async {
    final name = _person['name'] as String? ?? 'this person';

    final confirmed = await showSidePanel<bool>(
      context,
      builder: (context) => SidePanel(
        title: 'Reset $name’s authenticator?',
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(
              backgroundColor: Theme.of(context).colorScheme.error,
            ),
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Reset it'),
          ),
        ],
        child: const Text(
          'Their authenticator app stops working for EzBizi and they are '
          'signed out on every device. The next time they sign in they set '
          'up a new one themselves — you are never shown it, and neither is '
          'anybody else. Do this when the phone is lost or you think it is '
          'in the wrong hands.',
        ),
      ),
    );

    if (confirmed != true || !mounted) return;

    setState(() => _busy = true);
    final response = await widget.api.post(
      '/hr/people/${widget.personId}/totp/reset',
      const {},
    );
    if (!mounted) return;
    setState(() => _busy = false);

    if (!response.ok) {
      _snack(response.reason, isError: true);
      return;
    }

    _snack((response.body['data'] as Map?)?['note']?.toString() ?? 'Done.');
  }

  /// A single-use link the administrator hands over themselves. Returned on
  /// screen rather than emailed, because somebody locked out of their mailbox
  /// is the case this exists for.
  Future<void> _resetLink() async {
    setState(() => _busy = true);
    final response = await widget.api.post(
      '/hr/people/${widget.personId}/reset-link',
      const {},
    );
    if (!mounted) return;
    setState(() => _busy = false);

    if (!response.ok) {
      _snack(response.reason, isError: true);
      return;
    }

    final data = (response.body['data'] as Map?) ?? const {};
    final url = data['url']?.toString() ?? '';

    await showSidePanel<void>(
      context,
      builder: (context) => SidePanel(
        title: 'Password reset link for ${_person['name'] ?? 'this person'}',
        actions: [
          TextButton(
            onPressed: () async {
              await Clipboard.setData(ClipboardData(text: url));
              if (context.mounted) Navigator.of(context).pop();
            },
            child: const Text('Copy and close'),
          ),
        ],
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            SelectableText(url),
            const SizedBox(height: 12),
            Text(
              data['note']?.toString() ??
                  'Single use, valid one hour. Hand it over directly.',
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ],
        ),
      ),
    );
  }
}

// ─────────────────────────────────────────────────────────────────────────────
// The two sections that are forms
// ─────────────────────────────────────────────────────────────────────────────

typedef _Saver = Future<bool> Function(Map<String, dynamic> change);

/// A labelled read-only value, drawn like a field so a section reads as one
/// form whether a line is editable or not.
class _Field extends StatelessWidget {
  const _Field({
    required this.label,
    required this.child,
    this.why,
    this.empty = false,
  });

  final String label;
  final Widget child;
  final String? why;

  /// Amber and "Not filled in", as an empty Personal box is.
  final bool empty;

  @override
  Widget build(BuildContext context) => InputDecorator(
    isEmpty: empty,
    decoration: notFilledIn(
      context,
      InputDecoration(
        labelText: label,
        helperText: why,
        helperMaxLines: 3,
        border: const OutlineInputBorder(),
        // Enabled while empty: a disabled box draws no amber border.
        enabled: empty,
      ),
      empty: empty,
    ),
    child: empty ? const SizedBox.shrink() : child,
  );
}

/// Save and Discard, shown only when something changed.
class _SaveBar extends StatelessWidget {
  const _SaveBar({
    required this.label,
    required this.dirty,
    required this.onSave,
    required this.onDiscard,
  });

  final String label;
  final bool dirty;
  final VoidCallback onSave;
  final VoidCallback onDiscard;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 20),
    // A Wrap, not a Row: at phone width with large text the two buttons do not
    // fit side by side, and a Row would paint them past the edge.
    child: Wrap(
      spacing: 8,
      runSpacing: 8,
      children: [
        FilledButton(onPressed: dirty ? onSave : null, child: Text(label)),
        TextButton(
          onPressed: dirty ? onDiscard : null,
          child: const Text('Discard'),
        ),
      ],
    ),
  );
}

class _PersonalSection extends StatefulWidget {
  const _PersonalSection({
    super.key,
    required this.api,
    required this.person,
    required this.formats,
    required this.noEdit,
    required this.onSave,
  });

  final ApiClient api;
  final Map<String, dynamic> person;
  final DisplayFormats formats;
  final String? noEdit;
  final _Saver onSave;

  @override
  State<_PersonalSection> createState() => _PersonalSectionState();
}

class _PersonalSectionState extends State<_PersonalSection> {
  // The home address in its parts (Jose, 2026-09-30): the server composes
  // the one line contracts print from them.
  static const _texts = [
    'first_name',
    'middle_name',
    'last_name',
    'phone',
    'email',
    'address_line1',
    'address_line2',
    'city',
    'state',
    'postal_code',
    'country',
    'gender',
  ];

  static const _addressParts = [
    'address_line1',
    'address_line2',
    'city',
    'state',
    'postal_code',
    'country',
  ];

  /// What is stored for a box. A record with the one-line address and no
  /// parts at all (a server from before the parts) keeps that line as its
  /// street, rather than showing the address as gone.
  String _stored(String key) {
    final value = widget.person[key]?.toString() ?? '';
    if (key != 'address_line1' || value.isNotEmpty) return value;
    final noParts = _addressParts.every((k) => _blank(widget.person[k]));
    return noParts ? widget.person['address']?.toString() ?? '' : value;
  }

  /// What a box shows for what is stored: a phone as `+1 (214) 555-0102`,
  /// even one saved as bare digits before this was formatted.
  String _shown(String key) {
    final value = _stored(key);
    return key == 'phone' ? formatPhoneNumber(toE164(value) ?? value) : value;
  }

  late final Map<String, TextEditingController> _fields = {
    for (final key in _texts)
      key: TextEditingController(text: _shown(key))
        ..addListener(() => setState(() {})),
  };

  late String? _born = widget.person['date_of_birth']?.toString();
  late final _bornDay = TextEditingController(text: _born ?? '');

  @override
  void dispose() {
    for (final controller in _fields.values) {
      controller.dispose();
    }
    _bornDay.dispose();
    super.dispose();
  }

  Map<String, dynamic> get _change {
    final change = <String, dynamic>{};

    for (final key in _texts) {
      final now = _fields[key]!.text.trim();
      final was = _stored(key);
      // The phone is compared and sent as E.164, whatever it looks like on
      // screen: formatting a stored number is not a change to it.
      if (key == 'phone') {
        if (toE164(now) != toE164(was)) change[key] = toE164(now);
        continue;
      }
      // An emptied optional field is sent as null, which is what the column
      // holds for "not given"; an empty string would be a different answer.
      if (now != was) change[key] = now.isEmpty ? null : now;
    }

    // The address goes whole when any part of it changed: it is one address,
    // and the one line contracts print is composed from all of its parts.
    if (_addressParts.any(change.containsKey)) {
      for (final key in _addressParts) {
        final now = _fields[key]!.text.trim();
        change[key] = now.isEmpty ? null : now;
      }
    }

    if (_born != widget.person['date_of_birth']?.toString()) {
      change['date_of_birth'] = _born;
    }

    return change;
  }

  void _discard() {
    for (final key in _texts) {
      _fields[key]!.text = _shown(key);
    }
    setState(() => _born = widget.person['date_of_birth']?.toString());
    _bornDay.text = _born ?? '';
  }

  /// Gender is picked, not typed (Jose, 2026-11-06). A value saved before the
  /// picker stays selectable so opening a record never rewrites it.
  static const _fallbackGenders = [
    ('male', 'Male'),
    ('female', 'Female'),
    ('prefer_not_to_answer', 'Prefers not to answer'),
  ];

  /// The organization's choices from `gender_options`; a stored value that is
  /// none of them is offered as itself, so it shows as is.
  List<(String, String)> _genderOptions(String stored) {
    final raw = widget.person['gender_options'];
    final options = raw is List && raw.isNotEmpty
        ? [
            for (final o in raw)
              if (o is Map)
                ('${o['value'] ?? ''}', '${o['label'] ?? o['value'] ?? ''}'),
          ]
        : _fallbackGenders;
    final known = _genderValue(stored, options) != null;

    return [...options, if (stored.isNotEmpty && !known) (stored, stored)];
  }

  /// The option a stored value is, matched case-insensitively on value or
  /// label: older rows hold "Male", newer ones "male".
  String? _genderValue(String stored, [List<(String, String)>? options]) {
    if (stored.isEmpty) return null;
    final lower = stored.toLowerCase();
    for (final o in options ?? _genderOptions(stored)) {
      if (o.$1.toLowerCase() == lower || o.$2.toLowerCase() == lower) {
        return o.$1;
      }
    }

    return null;
  }

  Future<void> _copy(String value) async {
    await Clipboard.setData(ClipboardData(text: value));
    if (!mounted) return;
    ScaffoldMessenger.maybeOf(
      context,
    )?.showSnackBar(const SnackBar(content: Text('Copied.')));
  }

  /// The copy button every field ends in (design 186).
  Widget _copyButton(String key, String Function() value) => IconButton(
    key: ValueKey('hr-copy:$key'),
    tooltip: 'Copy',
    icon: const Icon(Icons.copy_outlined, size: 18),
    onPressed: () => _copy(value()),
  );

  @override
  Widget build(BuildContext context) {
    final editable = widget.noEdit == null;
    final gender = _fields['gender']!.text.trim();

    Widget text(String key, String label, {int lines = 1}) => TextField(
      controller: _fields[key],
      enabled: editable,
      maxLines: lines,
      // A phone formats as it is typed, as it does on Your account.
      keyboardType: key == 'phone' ? TextInputType.phone : null,
      inputFormatters: key == 'phone'
          ? const [PhoneNumberInputFormatter()]
          : null,
      // Amber and saying so when empty, label above: as Web Management's
      // fields (Jose, 2026-09-29, "like we do on marketing SEO").
      decoration: notFilledIn(
        context,
        InputDecoration(
          labelText: label,
          border: const OutlineInputBorder(),
          suffixIcon: _copyButton(key, () => _fields[key]!.text.trim()),
        ),
        empty: _personalBoxes.contains(key) && _blank(_fields[key]!.text),
      ),
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.noEdit != null) ...[
          ErrorNote(widget.noEdit!),
          const SizedBox(height: 16),
        ],
        _Pair(
          text('first_name', 'First name'),
          text('middle_name', 'Middle name'),
        ),
        const SizedBox(height: 14),
        _Pair(text('last_name', 'Last name'), text('phone', 'Phone')),
        const SizedBox(height: 14),
        // The lookup and the parts it fills, as on Your account.
        AddressFields(
          key: const ValueKey('tour-hr-record-address'),
          api: widget.api,
          line1: _fields['address_line1']!,
          line2: _fields['address_line2']!,
          city: _fields['city']!,
          state: _fields['state']!,
          postal: _fields['postal_code']!,
          country: _fields['country']!,
          enabled: editable,
          flagEmpty: true,
          copy: (field, box) => _copyButton(field, () => box.text.trim()),
        ),
        const SizedBox(height: 14),
        _Pair(
          // Typed or picked inline, the house date control, not a modal
          // date picker; amber while empty like the boxes beside it.
          CalendarDayField(
            key: const ValueKey('hr-date-of-birth'),
            controller: _bornDay,
            formats: widget.formats,
            label: 'Date of birth',
            enabled: editable,
            firstDate: DateTime(1900),
            lastDate: DateTime.now().subtract(const Duration(days: 1)),
            flagEmpty: true,
            // Full width, so the row has no gap (Jose, 2026-11-06).
            fill: true,
            trailing: _copyButton('date_of_birth', () => _bornDay.text),
            onChanged: (v) => setState(() => _born = v.isEmpty ? null : v),
          ),
          SearchPickerField<String>(
            key: const ValueKey('hr-gender'),
            label: 'Gender',
            hint: 'Not filled in',
            border: const OutlineInputBorder(),
            value: _genderValue(gender),
            options: [
              for (final o in _genderOptions(gender))
                SearchOption(value: o.$1, label: o.$2),
            ],
            allowClear: true,
            onChanged: editable
                ? (v) => setState(() => _fields['gender']!.text = v ?? '')
                : null,
          ),
        ),
        const SizedBox(height: 14),
        // Their sign-in email (Jose 2026-12-03). The server keeps it unique,
        // tells the old address and asks the new one to confirm itself.
        text('email', 'Email (sign-in)'),
        if (editable)
          _SaveBar(
            label: 'Save personal details',
            dirty: _change.isNotEmpty,
            onSave: () => widget.onSave(_change),
            onDiscard: _discard,
          ),
      ],
    );
  }
}

class _EmploymentSection extends StatefulWidget {
  const _EmploymentSection({
    super.key,
    required this.api,
    required this.personId,
    required this.onPlaces,
    required this.person,
    required this.options,
    required this.cannotChangeRole,
    required this.formats,
    required this.noEdit,
    required this.onSave,
  });

  final ApiClient api;
  final String personId;

  /// The record the places endpoints answer with (design 188).
  final ValueChanged<Map<String, dynamic>> onPlaces;
  final Map<String, dynamic> person;
  final AssignmentOptions options;
  final String? cannotChangeRole;
  final DisplayFormats formats;
  final String? noEdit;
  final _Saver onSave;

  @override
  State<_EmploymentSection> createState() => _EmploymentSectionState();
}

class _EmploymentSectionState extends State<_EmploymentSection> {
  String? get _savedRole =>
      (widget.person['role'] as Map<String, dynamic>?)?['id']?.toString();
  bool get _savedActive => widget.person['is_active'] != false;
  String? get _savedStart => widget.person['started_on']?.toString();

  late String? _role = _savedRole;

  // A title within their role (Jose 2026-12-04): a name only, never access.
  String? get _savedTitle =>
      (widget.person['role'] as Map<String, dynamic>?)?['title_id']?.toString();
  late String? _title = _savedTitle;
  List<Map<String, dynamic>> _titles = const [];

  @override
  void initState() {
    super.initState();
    _loadTitles();
  }

  Future<void> _loadTitles() async {
    final r = await widget.api.get('/roles/hierarchy');
    if (!mounted || !r.ok) return;
    setState(
      () => _titles = ((r.body['titles'] as List?) ?? const [])
          .whereType<Map<String, dynamic>>()
          .toList(),
    );
  }

  late bool _active = _savedActive;
  late String? _start = _savedStart;
  // Full or part time; '' is "from their schedule" (Eric, 2026-11-25).
  String get _savedHours => widget.person['hours_type']?.toString() ?? '';
  late String _hours = _savedHours;
  late final _startDay = TextEditingController(text: _savedStart ?? '');

  @override
  void dispose() {
    _startDay.dispose();
    super.dispose();
  }

  Map<String, dynamic> get _change => {
    if (_role != _savedRole && _role != null) 'role_id': _role,
    if (_title != _savedTitle) 'role_title_id': _title,
    if (_active != _savedActive) 'is_active': _active,
    if (_start != _savedStart && _start != null) 'started_on': _start,
    if (_hours != _savedHours) 'hours_type': _hours.isEmpty ? null : _hours,
  };

  @override
  Widget build(BuildContext context) {
    final editable = widget.noEdit == null;
    final roleRefused = widget.noEdit ?? widget.cannotChangeRole;
    final joined = DateTime.tryParse(
      widget.person['joined_at']?.toString() ?? '',
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.noEdit != null) ...[
          ErrorNote(widget.noEdit!),
          const SizedBox(height: 16),
        ],
        SearchPickerField<String>(
          key: const ValueKey('tour-hr-record-role'),
          label: 'Role',
          value: _role,
          // Shown and refused rather than hidden. §4: nobody hands out what
          // they do not hold, and a role missing from the list leaves somebody
          // unable to tell that from "we have no such role".
          options: [
            for (final role in widget.options.roles)
              SearchOption(
                value: role.id,
                label: role.name,
                enabled: role.assignable,
                detail: role.assignable
                    ? null
                    : 'Your own role does not hold everything in this one, so '
                          'you cannot give it out.',
              ),
          ],
          // Said beside the control it is about, not once at the top of the
          // screen where nobody connects it to a greyed field.
          helperText:
              roleRefused ??
              'A role is organization-wide: changing it changes what they '
                  'reach everywhere.',
          helperMaxLines: 4,
          onChanged: roleRefused == null
              ? (value) => setState(() {
                  if (value != _role) _title = null;
                  _role = value;
                })
              : null,
        ),
        if (_titles.any((t) => t['role_id'] == _role)) ...[
          const SizedBox(height: 16),
          SearchPickerField<String>(
            key: const ValueKey('hr-record-title'),
            label: 'Title',
            value: _title,
            hint: 'No title',
            allowClear: true,
            options: [
              for (final t in _titles)
                if (t['role_id'] == _role)
                  SearchOption(
                    value: t['id'] as String,
                    label: t['name'] as String,
                  ),
            ],
            helperText:
                'A name within their role. It changes nothing they can do.',
            onChanged: editable ? (v) => setState(() => _title = v) : null,
          ),
        ],
        const SizedBox(height: 16),
        Text('Status', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: 6),
        SegmentedButton<bool>(
          key: const ValueKey('tour-hr-record-status'),
          segments: const [
            ButtonSegment(value: true, label: Text('Active')),
            ButtonSegment(value: false, label: Text('Inactive')),
          ],
          selected: {_active},
          onSelectionChanged: editable
              ? (value) => setState(() => _active = value.first)
              : null,
        ),
        const SizedBox(height: 16),
        Text('Hours', style: Theme.of(context).textTheme.labelLarge),
        const SizedBox(height: 6),
        SegmentedButton<String>(
          key: const ValueKey('hr-record-hours-type'),
          segments: const [
            ButtonSegment(value: 'full_time', label: Text('Full time')),
            ButtonSegment(value: 'part_time', label: Text('Part time')),
            ButtonSegment(value: '', label: Text('From schedule')),
          ],
          selected: {_hours},
          onSelectionChanged: editable
              ? (value) => setState(() => _hours = value.first)
              : null,
        ),
        const SizedBox(height: 4),
        Text(
          'From schedule: 30 hours a week or more counts as full time.',
          style: Theme.of(context).textTheme.bodySmall,
        ),
        const SizedBox(height: 16),
        _Pair(
          CalendarDayField(
            key: const ValueKey('hr-start-date'),
            controller: _startDay,
            formats: widget.formats,
            label: 'Start date',
            helper: 'The day they started here. Paid time off counts from it.',
            enabled: editable,
            flagEmpty: true,
            onChanged: (v) => setState(() => _start = v.isEmpty ? null : v),
          ),
          _Field(
            label: 'Account created',
            why: 'When EzBizi got them, not when they started.',
            child: Text(
              joined == null ? '—' : widget.formats.formatDate(joined),
            ),
          ),
        ),
        const SizedBox(height: 14),
        // Several places, added and removed one at a time (design 188).
        _WorksAt(
          api: widget.api,
          personId: widget.personId,
          person: widget.person,
          options: widget.options,
          editable: editable,
          onPlaces: widget.onPlaces,
        ),
        if (editable)
          _SaveBar(
            label: 'Save employment',
            dirty: _change.isNotEmpty,
            onSave: () => widget.onSave(_change),
            onDiscard: () => setState(() {
              _role = _savedRole;
              _active = _savedActive;
              _hours = _savedHours;
              _start = _savedStart;
              _startDay.text = _savedStart ?? '';
            }),
          ),
      ],
    );
  }
}

/// Two fields side by side when there is room, stacked when there is not.
/// Where somebody works, one row per place (design 188): Add place and an
/// inline two-step remove. The server refuses their last place with its own
/// sentence, so that row says it instead of offering ×.
class _WorksAt extends StatefulWidget {
  const _WorksAt({
    required this.api,
    required this.personId,
    required this.person,
    required this.options,
    required this.editable,
    required this.onPlaces,
  });

  final ApiClient api;
  final String personId;
  final Map<String, dynamic> person;
  final AssignmentOptions options;
  final bool editable;
  final ValueChanged<Map<String, dynamic>> onPlaces;

  static const lastPlace =
      'This is the only place they work. Add another first.';

  @override
  State<_WorksAt> createState() => _WorksAtState();
}

class _WorksAtState extends State<_WorksAt> {
  String? _confirming;
  bool _busy = false;
  String? _error;

  List<Map<String, dynamic>> get _places =>
      (widget.person['assignments'] as List<dynamic>? ?? const [])
          .whereType<Map<String, dynamic>>()
          .toList();

  static String _label(Map<String, dynamic> place) {
    final name = place['name']?.toString() ?? '';
    final company = place['company']?.toString() ?? '';
    return company.isEmpty ? name : '$company · $name';
  }

  static String _kind(Map<String, dynamic> place) => switch (place['type']) {
    'organization' => 'Organization · covers every company',
    'company' => 'Company · covers its branches',
    _ => 'Branch',
  };

  Future<void> _send(Future<ApiResponse> call) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    final response = await call;
    if (!mounted) return;
    setState(() {
      _busy = false;
      _confirming = null;
      if (!response.ok) _error = response.reason;
    });
    if (response.ok) {
      widget.onPlaces(Map<String, dynamic>.from(response.data as Map));
    }
  }

  Future<void> _add() async {
    final have = {for (final p in _places) '${p['type']}:${p['scope_id']}'};
    final picked = await showSearchPicker<String>(
      context,
      title: 'Add place',
      options: [
        // Switched-off places are not offered (Jose, 2026-11-10).
        for (final scope in widget.options.scopes)
          if (!have.contains(scope.value) && scope.isActive)
            SearchOption(value: scope.value, label: scope.pathLabel),
      ],
    );
    if (picked == null || !mounted) return;
    await _send(
      widget.api.post('/hr/people/${widget.personId}/places', {
        'scope_type': picked.split(':').first,
        'scope_id': picked.split(':').last,
      }),
    );
  }

  Widget? _trailing(ThemeData theme, Map<String, dynamic> place, int count) {
    if (!widget.editable || count == 1) return null;
    final id = place['id']?.toString();
    if (_confirming != id) {
      return IconButton(
        key: ValueKey('hr-place-x:$id'),
        tooltip: 'Remove this place',
        icon: const Icon(Icons.close, size: 18),
        onPressed: _busy ? null : () => setState(() => _confirming = id),
      );
    }

    return Wrap(
      spacing: 4,
      children: [
        FilledButton(
          key: ValueKey('hr-place-remove:$id'),
          style: FilledButton.styleFrom(
            backgroundColor: theme.colorScheme.error,
            foregroundColor: theme.colorScheme.onError,
          ),
          onPressed: _busy
              ? null
              : () => _send(
                  widget.api.delete('/hr/people/${widget.personId}/places/$id'),
                ),
          child: const Text('Remove'),
        ),
        TextButton(
          onPressed: () => setState(() => _confirming = null),
          child: const Text('Cancel'),
        ),
      ],
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final places = _places;
    final role = roleLabel(widget.person['role']);

    return Card(
      key: const ValueKey('hr-works-at'),
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 8, 8, 12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text('Works at', style: theme.textTheme.titleSmall),
                ),
                if (widget.editable && widget.options.scopes.isNotEmpty)
                  TextButton.icon(
                    key: const ValueKey('hr-add-place'),
                    onPressed: _busy ? null : _add,
                    icon: const Icon(Icons.add, size: 18),
                    label: const Text('Add place'),
                  ),
              ],
            ),
            if (places.isEmpty) const Text('—'),
            for (final place in places)
              ListTile(
                key: ValueKey('hr-place:${place['id']}'),
                dense: true,
                contentPadding: EdgeInsets.zero,
                leading: Icon(
                  place['type'] == 'franchise'
                      ? Icons.storefront_outlined
                      : Icons.account_tree_outlined,
                  size: 20,
                ),
                title: Text(
                  _label(place),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
                subtitle: Text(
                  places.length == 1 && widget.editable
                      ? _WorksAt.lastPlace
                      : _kind(place),
                ),
                trailing: _trailing(theme, place, places.length),
              ),
            if (_error != null) ErrorNote(_error!),
            if (role != null)
              Padding(
                padding: const EdgeInsets.only(top: 6, right: 8),
                child: Text(
                  'Their role, $role, applies at every place above. A company '
                  'covers its branches; the organization covers every company.',
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// Upload or remove somebody's photo (design 186). Pops true on a change.
class _PhotoPanel extends StatefulWidget {
  const _PhotoPanel({
    required this.api,
    required this.personId,
    required this.name,
    required this.hasAvatar,
    required this.version,
    this.self = false,
  });

  final ApiClient api;
  final String personId;
  final String name;
  final bool hasAvatar;
  final String version;

  /// My Info: their own photo, through /me/avatar.
  final bool self;

  @override
  State<_PhotoPanel> createState() => _PhotoPanelState();
}

class _PhotoPanelState extends State<_PhotoPanel> {
  String? _error;
  bool _busy = false;
  bool _confirmRemove = false;

  String get _path =>
      widget.self ? '/me/avatar' : '/hr/people/${widget.personId}/avatar';

  /// Pick, crop to the circle, upload, as Your account does.
  Future<void> _upload() async {
    final picked = await Files.pickImage();
    if (picked == null || !mounted) return;
    final cropped = await showSidePanel<Uint8List>(
      context,
      builder: (_) => LogoCropper(
        bytes: Uint8List.fromList(picked.bytes),
        shapes: const {
          'square': {
            'width': 512,
            'height': 512,
            'label': 'Photo',
            'help': 'Drag to choose what sits inside the circle.',
          },
        },
      ),
    );
    if (cropped == null || !mounted) return;
    setState(() => _busy = true);
    final response = await widget.api.postFile(
      _path,
      'photo',
      'avatar.png',
      cropped,
    );
    if (!mounted) return;
    if (!response.ok) {
      setState(() {
        _busy = false;
        _error = response.reason;
      });
      return;
    }
    Navigator.of(context).pop(true);
  }

  Future<void> _remove() async {
    setState(() => _busy = true);
    final response = await widget.api.delete(_path);
    if (!mounted) return;
    if (!response.ok) {
      setState(() {
        _busy = false;
        _error = response.message;
      });
      return;
    }
    Navigator.of(context).pop(true);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return SidePanel(
      title: '${widget.name}’s photo',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Center(
            child: UserAvatar(
              api: widget.api,
              userId: widget.personId,
              name: widget.name,
              radius: 60,
              hasAvatar: widget.hasAvatar,
              version: widget.version,
            ),
          ),
          const SizedBox(height: 20),
          if (_error != null) ...[
            ErrorNote(_error!),
            const SizedBox(height: 12),
          ],
          FilledButton.icon(
            key: const ValueKey('hr-photo-upload'),
            onPressed: _busy ? null : _upload,
            icon: const Icon(Icons.upload_outlined),
            label: Text(
              widget.hasAvatar ? 'Upload a new photo' : 'Upload a photo',
            ),
          ),
          const SizedBox(height: 6),
          Text(
            'JPG, PNG or WebP, up to 5 MB.',
            style: Theme.of(context).textTheme.bodySmall,
          ),
          if (widget.hasAvatar) ...[
            const SizedBox(height: 16),
            // An inline two-step; red only here.
            if (!_confirmRemove)
              TextButton(
                key: const ValueKey('hr-photo-remove'),
                style: TextButton.styleFrom(foregroundColor: scheme.error),
                onPressed: _busy
                    ? null
                    : () => setState(() => _confirmRemove = true),
                child: const Text('Remove photo'),
              )
            else
              Row(
                children: [
                  Expanded(
                    child: Text(
                      'Remove it? Their initials show instead.',
                      style: TextStyle(color: scheme.error),
                    ),
                  ),
                  TextButton(
                    onPressed: () => setState(() => _confirmRemove = false),
                    child: const Text('Keep'),
                  ),
                  FilledButton(
                    key: const ValueKey('hr-photo-remove-confirm'),
                    style: FilledButton.styleFrom(
                      backgroundColor: scheme.error,
                      foregroundColor: scheme.onError,
                    ),
                    onPressed: _busy ? null : _remove,
                    child: const Text('Remove'),
                  ),
                ],
              ),
          ],
        ],
      ),
    );
  }
}

class _Pair extends StatelessWidget {
  const _Pair(this.left, this.right);

  final Widget left;
  final Widget right;

  @override
  Widget build(BuildContext context) => LayoutBuilder(
    builder: (context, constraints) => constraints.maxWidth < 480
        ? Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [left, const SizedBox(height: 14), right],
          )
        : Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(child: left),
              const SizedBox(width: 14),
              Expanded(child: right),
            ],
          ),
  );
}

/// What onboarding collected: their onboardings, each opened full page.
///
/// Read only, and not re-drawn here. The answers are answers to one pinned
/// contract version's questions, masked where sensitive with an audited
/// reveal, and the form widget is what draws them — a second renderer would be
/// a second place for a sensitive value to be shown in the clear by accident.
class _OnboardingSection extends StatefulWidget {
  const _OnboardingSection({
    required this.api,
    required this.person,
    required this.formats,
    required this.onOpen,
  });

  final ApiClient api;
  final Map<String, dynamic> person;
  final DisplayFormats formats;
  final ValueChanged<String> onOpen;

  @override
  State<_OnboardingSection> createState() => _OnboardingSectionState();
}

class _OnboardingSectionState extends State<_OnboardingSection> {
  bool _loading = true;
  String? _error;
  List<OnboardingSummary> _theirs = const [];

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final id = widget.person['id']?.toString();
    final response = await widget.api.get('/hr/onboardings', {
      'user_id': '$id',
      'per_page': '50',
    });

    if (!mounted) return;

    setState(() {
      _loading = false;
      if (!response.ok) {
        _error = response.reason;
        return;
      }
      // Filtered here as well as on the server: the endpoint used to answer
      // with everything the reader may see, and an older record past the first
      // page was reported as never collected.
      _theirs = OnboardingSummary.listFrom(
        response.data,
      ).where((row) => row.userId == id).toList();
    });
  }

  @override
  Widget build(BuildContext context) {
    return AsyncBody(
      loading: _loading,
      error: _error,
      onRetry: _load,
      child: _theirs.isEmpty
          ? Text(
              'Nothing has been collected about ${widget.person['name']} yet. '
              'Onboarding is what asks the questions, and nobody has started '
              'one for them.',
            )
          : Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  'What they filled in and signed. Read only — it is the record '
                  'of what they agreed to.',
                  style: Theme.of(context).textTheme.bodySmall,
                ),
                const SizedBox(height: 8),
                for (final row in _theirs)
                  Card(
                    child: ListTile(
                      title: Text(row.contractName),
                      subtitle: Text(
                        [
                          if (row.version != null) 'version ${row.version}',
                          onboardingStatusLabel(row.status),
                          formatStamp(
                            row.completedAt ?? row.startedAt,
                            '',
                            formats: widget.formats,
                          ),
                        ].where((part) => part.isNotEmpty).join(' · '),
                      ),
                      trailing: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          if (row.downloadable && row.status == 'completed')
                            IconButton(
                              key: Key('record-onboarding-download-${row.id}'),
                              tooltip: 'Download the signed PDF',
                              icon: const Icon(
                                Icons.download_outlined,
                                size: 20,
                              ),
                              onPressed: () async {
                                final refusal = await downloadSignedPdf(
                                  widget.api,
                                  row,
                                );
                                if (refusal == null || !context.mounted) return;
                                ScaffoldMessenger.of(context).showSnackBar(
                                  SnackBar(content: Text(refusal)),
                                );
                              },
                            ),
                          const Icon(Icons.chevron_right),
                        ],
                      ),
                      onTap: () => widget.onOpen(row.id),
                    ),
                  ),
              ],
            ),
    );
  }
}

// ─────────────────────────────────────────────────────────────────────────────
// The four lists of 2026-09-29: emergency contacts, pay, equipment, notes
// ─────────────────────────────────────────────────────────────────────────────

enum _FieldType { text, multiline, date, number, choice }

class _FieldSpec {
  const _FieldSpec(
    this.key,
    this.label,
    this.type, {
    this.required = false,
    this.options = const {},
  });

  final String key;
  final String label;
  final _FieldType type;
  final bool required;

  /// value => label, for [_FieldType.choice].
  final Map<String, String> options;
}

/// One kind of list on a person's record, and everything that differs between
/// the four: where it is written, what a row says, and what the form asks.
class _DetailKind {
  const _DetailKind({
    required this.path,
    required this.noun,
    required this.empty,
    required this.fields,
    required this.title,
    required this.subtitle,
    this.intro,
    this.returnable = false,
    this.counted = false,
    this.tag,
  });

  /// A state beside the title (a certification's Expired / Expires soon).
  final Widget? Function(Map<String, dynamic> row)? tag;

  /// The `{kind}` in `hr/people/{user}/details/{kind}`.
  final String path;
  final String noun;
  final String empty;
  final String? intro;
  final List<_FieldSpec> fields;
  final String Function(Map<String, dynamic> row, DisplayFormats formats) title;
  final String Function(Map<String, dynamic> row, DisplayFormats formats)
  subtitle;

  /// Equipment is handed back rather than deleted: the row stays as the record
  /// of what was returned.
  final bool returnable;

  /// Empty counts as not filled in: amber, and one on the list's number
  /// (HrPeopleController::index). Not notes or equipment: most people have
  /// none of either, and that is not a gap.
  final bool counted;

  static String _date(Object? iso, DisplayFormats formats) {
    final at = DateTime.tryParse(iso?.toString() ?? '');
    // An instant (a note's time) is UTC: shown on the reader's day. A plain
    // date parses as local and stays as it is (full-code audit, 2026-11-27).
    return at == null ? '' : formats.formatDate(at.isUtc ? at.toLocal() : at);
  }

  static String _join(List<String?> parts) =>
      parts.where((p) => p != null && p.trim().isNotEmpty).join(' · ');

  static final contacts = _DetailKind(
    path: 'emergency-contacts',
    noun: 'emergency contact',
    empty: 'No emergency contact recorded.',
    counted: true,
    fields: const [
      _FieldSpec('name', 'Name', _FieldType.text, required: true),
      _FieldSpec('relationship', 'Relationship', _FieldType.text),
      _FieldSpec('phone', 'Phone', _FieldType.text),
    ],
    title: (row, _) => row['name']?.toString() ?? '',
    subtitle: (row, _) =>
        _join([row['relationship']?.toString(), row['phone']?.toString()]),
  );

  static const _periods = {
    'hour': 'an hour',
    'week': 'a week',
    'month': 'a month',
    'year': 'a year',
  };

  static final pay = _DetailKind(
    path: 'pay-rates',
    noun: 'pay rate',
    empty: 'No pay rate recorded.',
    counted: true,
    intro:
        'A raise is a new rate from a new date; the old one stays as history. '
        'Seen and changed only by roles given pay.',
    fields: const [
      _FieldSpec(
        'basis',
        'Paid',
        _FieldType.choice,
        required: true,
        options: {'hourly': 'Hourly', 'salary': 'Salary'},
      ),
      _FieldSpec('amount', 'Amount', _FieldType.number, required: true),
      _FieldSpec(
        'period',
        'Per',
        _FieldType.choice,
        required: true,
        options: {
          'hour': 'Hour',
          'week': 'Week',
          'month': 'Month',
          'year': 'Year',
        },
      ),
      _FieldSpec('effective_on', 'From', _FieldType.date, required: true),
      _FieldSpec('note', 'Note', _FieldType.multiline),
    ],
    title: (row, _) =>
        '${row['amount']} ${_periods[row['period']] ?? row['period']}',
    subtitle: (row, formats) => _join([
      row['_when']?.toString(),
      row['basis'] == 'salary' ? 'Salary' : 'Hourly',
      'from ${_date(row['effective_on'], formats)}',
      NotesMarkup.plain(row['note']?.toString()),
    ]),
  );

  static final equipment = _DetailKind(
    path: 'equipment',
    noun: 'item',
    empty: 'Nothing recorded as held.',
    returnable: true,
    fields: const [
      _FieldSpec('name', 'Item', _FieldType.text, required: true),
      _FieldSpec(
        'category',
        'Kind',
        _FieldType.choice,
        required: true,
        options: {'tool': 'Tool', 'equipment': 'Equipment'},
      ),
      _FieldSpec('quantity', 'Quantity', _FieldType.number),
      _FieldSpec('identifier', 'Serial or asset tag', _FieldType.text),
      _FieldSpec('issued_on', 'Issued', _FieldType.date),
      _FieldSpec('note', 'Note', _FieldType.multiline),
    ],
    title: (row, _) {
      final quantity = row['quantity'] as int? ?? 1;
      return quantity > 1 ? '${row['name']} ×$quantity' : '${row['name']}';
    },
    subtitle: (row, formats) => _join([
      row['category'] == 'tool' ? 'Tool' : 'Equipment',
      row['identifier']?.toString(),
      if (row['issued_on'] != null)
        'issued ${_date(row['issued_on'], formats)}',
      row['returned_on'] == null
          ? 'still held'
          : 'returned ${_date(row['returned_on'], formats)}',
    ]),
  );

  /// Jose, 2026-11-20 (server b8a197b15): soonest expiry first.
  static final certifications = _DetailKind(
    path: 'certifications',
    noun: 'certification',
    empty: 'No certifications recorded.',
    fields: const [
      _FieldSpec('name', 'Certification', _FieldType.text, required: true),
      _FieldSpec('issuer', 'Issued by', _FieldType.text),
      _FieldSpec('number', 'Number', _FieldType.text),
      _FieldSpec('issued_on', 'Issued', _FieldType.date),
      _FieldSpec('expires_on', 'Expires', _FieldType.date),
      _FieldSpec('note', 'Note', _FieldType.multiline),
    ],
    title: (row, _) => row['name']?.toString() ?? '',
    subtitle: (row, formats) => _join([
      row['issuer']?.toString(),
      if ('${row['number'] ?? ''}'.isNotEmpty) '#${row['number']}',
      if (row['expires_on'] != null)
        'expires ${_date(row['expires_on'], formats)}',
    ]),
    tag: (row) {
      final expires = DateTime.tryParse('${row['expires_on'] ?? ''}');
      if (expires == null) return null;
      final now = DateTime.now();
      final today = DateTime(now.year, now.month, now.day);
      final day = DateTime(expires.year, expires.month, expires.day);
      if (day.isBefore(today)) {
        return Tag(
          'Expired',
          key: ValueKey('cert-expired-${row['id']}'),
          bad: true,
        );
      }
      final warn = (row['_warn_days'] as num?)?.toInt() ?? 60;
      return day.difference(today).inDays <= warn
          ? Tag(
              'Expires soon',
              key: ValueKey('cert-expiring-${row['id']}'),
              warn: true,
            )
          : null;
    },
  );

  static final ptoUsed = _DetailKind(
    path: 'pto-used',
    noun: 'days used',
    empty: 'No days recorded as used.',
    intro:
        'Days they have already taken, so the balance starts right. The day '
        'is optional: leave it empty for days taken before EzBizi.',
    fields: const [
      _FieldSpec('days', 'Days', _FieldType.number, required: true),
      _FieldSpec('used_on', 'Day off', _FieldType.date),
      _FieldSpec('note', 'Note', _FieldType.multiline),
    ],
    title: (row, _) {
      final n = (row['days'] as num?) ?? 0;
      return n == 1 ? '1 day used' : '$n days used';
    },
    subtitle: (row, formats) => _join([
      row['used_on'] == null ? 'before EzBizi' : _date(row['used_on'], formats),
      NotesMarkup.plain(row['note']?.toString()),
    ]),
  );

  static final notes = _DetailKind(
    path: 'notes',
    noun: 'note',
    empty: 'No notes yet.',
    intro: 'Kept for HR. The person does not see these.',
    fields: const [
      _FieldSpec('body', 'Note', _FieldType.multiline, required: true),
    ],
    title: (row, _) => row['body']?.toString() ?? '',
    subtitle: (row, formats) =>
        _join([row['author']?.toString(), _date(row['created_at'], formats)]),
  );
}

/// One of the four lists: its rows, and add, change, remove.
class _DetailList extends StatefulWidget {
  const _DetailList({
    super.key,
    required this.kind,
    required this.rows,
    required this.personId,
    required this.api,
    required this.formats,
    required this.refused,
    required this.onChanged,
    this.self = false,
  });

  /// My Info: the rows live under /hr/me.
  final bool self;

  final _DetailKind kind;
  final List<Map<String, dynamic>> rows;
  final String personId;
  final ApiClient api;
  final DisplayFormats formats;

  /// Why this reader may not change the list, or null when they may.
  final String? refused;
  final Future<void> Function() onChanged;

  @override
  State<_DetailList> createState() => _DetailListState();
}

class _DetailListState extends State<_DetailList> {
  bool _busy = false;

  String get _base => widget.self
      ? '/hr/me/${widget.kind.path}'
      : '/hr/people/${widget.personId}/details/${widget.kind.path}';

  Future<void> _write(Future<ApiResponse> Function() call) async {
    setState(() => _busy = true);
    final response = await call();
    if (!mounted) return;
    setState(() => _busy = false);

    if (!response.ok) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(response.reason),
          backgroundColor: Theme.of(context).colorScheme.error,
          behavior: SnackBarBehavior.floating,
          width: 420,
        ),
      );
      return;
    }

    await widget.onChanged();
  }

  Future<void> _edit([Map<String, dynamic>? row]) async {
    final values = await showSidePanel<Map<String, dynamic>>(
      context,
      builder: (_) =>
          _DetailForm(kind: widget.kind, initial: row, formats: widget.formats),
    );

    if (values == null || !mounted) return;

    await _write(
      () => row == null
          ? widget.api.post(_base, values)
          : widget.api.patch('$_base/${row['id']}', values),
    );
  }

  Future<void> _remove(Map<String, dynamic> row) async {
    final sure = await showSidePanel<bool>(
      context,
      builder: (context) => SidePanel(
        title: 'Remove this ${widget.kind.noun}?',
        actions: [
          TextButton(
            onPressed: () => Navigator.of(context).pop(false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            style: FilledButton.styleFrom(
              backgroundColor: Theme.of(context).colorScheme.error,
            ),
            onPressed: () => Navigator.of(context).pop(true),
            child: const Text('Remove'),
          ),
        ],
        child: Text(widget.kind.title(row, widget.formats)),
      ),
    );

    if (sure != true || !mounted) return;

    await _write(() => widget.api.delete('$_base/${row['id']}'));
  }

  Future<void> _returned(Map<String, dynamic> row) => _write(
    () => widget.api.patch('$_base/${row['id']}', {
      'returned_on': formatCalendarDay(DateTime.now()),
    }),
  );

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final editable = widget.refused == null && !_busy;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.refused != null) ...[
          ErrorNote(widget.refused!),
          const SizedBox(height: 12),
        ],
        if (widget.kind.intro != null) ...[
          Text(widget.kind.intro!, style: theme.textTheme.bodySmall),
          const SizedBox(height: 12),
        ],
        if (widget.rows.isEmpty && widget.kind.counted)
          Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: _Field(
              label:
                  widget.kind.noun[0].toUpperCase() +
                  widget.kind.noun.substring(1),
              empty: true,
              child: const SizedBox.shrink(),
            ),
          )
        else if (widget.rows.isEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: 12),
            child: Text(widget.kind.empty),
          ),
        for (final row in widget.rows)
          Card(
            child: ListTile(
              title: switch (widget.kind.tag?.call(row)) {
                final Widget tag => Wrap(
                  spacing: 8,
                  crossAxisAlignment: WrapCrossAlignment.center,
                  children: [Text(widget.kind.title(row, widget.formats)), tag],
                ),
                // A note keeps its bold, italic and underline (Jose, 2026-11-25).
                _ when widget.kind == _DetailKind.notes => FormattedNotesText(
                  row['body']?.toString(),
                ),
                _ => Text(widget.kind.title(row, widget.formats)),
              },
              subtitle: Text(widget.kind.subtitle(row, widget.formats)),
              trailing: widget.refused != null
                  ? null
                  : Wrap(
                      spacing: 4,
                      crossAxisAlignment: WrapCrossAlignment.center,
                      children: [
                        if (widget.kind.returnable &&
                            row['returned_on'] == null)
                          TextButton(
                            onPressed: editable ? () => _returned(row) : null,
                            child: const Text('Mark returned'),
                          ),
                        IconButton(
                          tooltip: 'Change this ${widget.kind.noun}',
                          icon: const Icon(Icons.edit_outlined),
                          onPressed: editable ? () => _edit(row) : null,
                        ),
                        IconButton(
                          tooltip: 'Remove this ${widget.kind.noun}',
                          icon: const Icon(Icons.delete_outline),
                          onPressed: editable ? () => _remove(row) : null,
                        ),
                      ],
                    ),
            ),
          ),
        if (widget.refused == null)
          Align(
            alignment: Alignment.centerLeft,
            child: Padding(
              padding: const EdgeInsets.only(top: 8),
              child: FilledButton.icon(
                key: const ValueKey('tour-hr-record-add'),
                icon: const Icon(Icons.add),
                label: Text('Add ${widget.kind.noun}'),
                onPressed: editable ? () => _edit() : null,
              ),
            ),
          ),
      ],
    );
  }
}

/// The form for one row, in a side panel. Returns the values, or null.
class _DetailForm extends StatefulWidget {
  const _DetailForm({
    required this.kind,
    required this.initial,
    required this.formats,
  });

  final _DetailKind kind;
  final Map<String, dynamic>? initial;
  final DisplayFormats formats;

  @override
  State<_DetailForm> createState() => _DetailFormState();
}

class _DetailFormState extends State<_DetailForm> {
  late final Map<String, TextEditingController> _text = {
    for (final f in widget.kind.fields)
      if (f.type == _FieldType.text ||
          f.type == _FieldType.multiline ||
          f.type == _FieldType.number)
        f.key:
            (f.type == _FieldType.multiline
                  ? FormattedNotesController(
                      markup: widget.initial?[f.key]?.toString(),
                    )
                  : TextEditingController(
                      text: widget.initial?[f.key]?.toString() ?? '',
                    ))
              ..addListener(() => setState(() {})),
  };

  late final Map<String, String?> _picked = {
    for (final f in widget.kind.fields)
      if (f.type == _FieldType.date || f.type == _FieldType.choice)
        f.key:
            widget.initial?[f.key]?.toString() ??
            (f.type == _FieldType.choice ? f.options.keys.first : null),
  };

  /// Each date field's day, for the calendar field that shows it.
  late final Map<String, TextEditingController> _days = {
    for (final f in widget.kind.fields)
      if (f.type == _FieldType.date)
        f.key: TextEditingController(text: _picked[f.key] ?? ''),
  };

  @override
  void dispose() {
    for (final c in [..._text.values, ..._days.values]) {
      c.dispose();
    }
    super.dispose();
  }

  Object? _value(_FieldSpec f) {
    if (_text.containsKey(f.key)) {
      final box = _text[f.key]!;
      final text = box.text.trim();
      if (text.isEmpty) return null;
      // Notes keep their <b>/<i>/<u> (Jose, 2026-11-25).
      if (box is FormattedNotesController) return box.markup.trim();
      return f.key == 'quantity' ? int.tryParse(text) : text;
    }
    return _picked[f.key];
  }

  bool get _complete =>
      widget.kind.fields.every((f) => !f.required || _value(f) != null);

  Widget _field(_FieldSpec f) {
    switch (f.type) {
      case _FieldType.choice:
        return Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(f.label, style: Theme.of(context).textTheme.labelLarge),
            const SizedBox(height: 6),
            SegmentedButton<String>(
              segments: [
                for (final entry in f.options.entries)
                  ButtonSegment(value: entry.key, label: Text(entry.value)),
              ],
              selected: {_picked[f.key] ?? f.options.keys.first},
              onSelectionChanged: (v) =>
                  setState(() => _picked[f.key] = v.first),
            ),
          ],
        );
      case _FieldType.date:
        return CalendarDayField(
          key: ValueKey('hr-detail-${f.key}'),
          controller: _days[f.key]!,
          formats: widget.formats,
          label: f.label,
          firstDate: DateTime(1900),
          lastDate: DateTime(DateTime.now().year + 2),
          onChanged: (v) =>
              setState(() => _picked[f.key] = v.isEmpty ? null : v),
        );
      case _FieldType.multiline:
        return FormattedNotesField(
          controller: _text[f.key]! as FormattedNotesController,
          label: f.label,
        );
      case _FieldType.text:
      case _FieldType.number:
        return TextField(
          controller: _text[f.key],
          maxLines: 1,
          keyboardType: f.type == _FieldType.number
              ? const TextInputType.numberWithOptions(decimal: true)
              : null,
          decoration: InputDecoration(
            labelText: f.label,
            border: const OutlineInputBorder(),
          ),
        );
    }
  }

  @override
  Widget build(BuildContext context) {
    return SidePanel(
      title: widget.initial == null
          ? 'Add ${widget.kind.noun}'
          : 'Change ${widget.kind.noun}',
      actions: [
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: const Text('Cancel'),
        ),
        FilledButton(
          onPressed: _complete
              ? () => Navigator.of(
                  context,
                ).pop({for (final f in widget.kind.fields) f.key: _value(f)})
              : null,
          child: const Text('Save'),
        ),
      ],
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          for (final f in widget.kind.fields) ...[
            _field(f),
            const SizedBox(height: 14),
          ],
        ],
      ),
    );
  }
}

/// What deleting somebody removes, read from the server's own dry run, and
/// their name typed back before anything happens (Jose, 2026-10-20).
class _DeletePanel extends StatefulWidget {
  const _DeletePanel({
    required this.api,
    required this.personId,
    required this.name,
  });

  final ApiClient api;
  final String personId;
  final String name;

  @override
  State<_DeletePanel> createState() => _DeletePanelState();
}

class _DeletePanelState extends State<_DeletePanel> {
  Map<String, dynamic>? _data;
  String? _error;
  String _typed = '';
  bool _busy = false;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    final response = await widget.api.get(
      '/hr/people/${widget.personId}/deletion',
    );
    if (!mounted) return;
    setState(() {
      if (response.ok) {
        _data = response.body['data'] as Map<String, dynamic>?;
      } else {
        _error = response.reason;
      }
    });
  }

  bool get _matches =>
      _typed.trim().toLowerCase() == widget.name.trim().toLowerCase() &&
      widget.name.trim().isNotEmpty;

  Future<void> _delete() async {
    setState(() {
      _busy = true;
      _error = null;
    });
    final response = await widget.api.deleteWithBody(
      '/hr/people/${widget.personId}',
      {'confirm': _typed.trim()},
    );
    if (!mounted) return;
    if (response.ok) {
      Navigator.of(context).pop(true);
      return;
    }
    setState(() {
      _busy = false;
      _error = response.reason;
    });
  }

  /// "emergency_contacts" reads as "Emergency contacts".
  static String _label(Object? table) {
    final words = '$table'.replaceAll('_', ' ').trim();
    return words.isEmpty ? words : words[0].toUpperCase() + words.substring(1);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final blocked = _data?['blocked_because'] as String?;
    final tables = [
      for (final t in ((_data?['preview'] as Map?)?['tables'] as List? ?? []))
        if (t is Map && ((t['rows'] as num?) ?? 0) > 0) t,
    ];
    final removed = [
      for (final t in tables)
        if (((t['rows_dropped'] as num?) ?? 0) > 0)
          '${_label(t['table'])}: ${t['rows_dropped']}',
    ];
    final blanked = [
      for (final t in tables)
        // A map of column to stand-in when there are any, an empty list when
        // not (PHP's empty array): read both (0.0.0461 crashed on the map).
        if (switch (t['columns_erased']) {
          Map m => m.isNotEmpty,
          List l => l.isNotEmpty,
          _ => false,
        })
          _label(t['table']),
    ];

    return SidePanel(
      title: 'Delete ${widget.name} permanently?',
      actions: [
        TextButton(
          onPressed: _busy ? null : () => Navigator.of(context).pop(false),
          child: const Text('Cancel'),
        ),
        FilledButton(
          key: const Key('delete-permanently-confirm'),
          style: FilledButton.styleFrom(
            backgroundColor: theme.colorScheme.error,
          ),
          onPressed: _matches && blocked == null && !_busy ? _delete : null,
          child: Text(_busy ? 'Deleting…' : 'Delete permanently'),
        ),
      ],
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          const Text(
            'This cannot be undone. They are signed out everywhere, their '
            'personal data is erased in every module, and their email and '
            'phone become free for a new account. Jobs, invoices, payroll '
            'totals and the audit log stay, with their name replaced by '
            '"Former staff".',
          ),
          const SizedBox(height: 16),
          if (_error != null) ...[
            ErrorNote(_error!),
            const SizedBox(height: 12),
          ],
          if (_data == null && _error == null)
            const LinearProgressIndicator()
          else if (blocked != null)
            ErrorNote(blocked)
          else if (_data != null) ...[
            if (removed.isNotEmpty) ...[
              Text('Removed', style: theme.textTheme.titleSmall),
              const SizedBox(height: 4),
              for (final line in removed) Text('• $line'),
              const SizedBox(height: 12),
            ],
            if (blanked.isNotEmpty) ...[
              Text('Erased, record kept', style: theme.textTheme.titleSmall),
              const SizedBox(height: 4),
              for (final line in blanked) Text('• $line'),
              const SizedBox(height: 16),
            ],
            Text(
              'Type their name, ${widget.name}, to confirm.',
              style: theme.textTheme.bodySmall,
            ),
            const SizedBox(height: 6),
            TextField(
              key: const Key('delete-permanently-name'),
              enabled: !_busy,
              decoration: const InputDecoration(
                border: OutlineInputBorder(),
                hintText: 'Their name',
              ),
              onChanged: (value) => setState(() => _typed = value),
            ),
          ],
        ],
      ),
    );
  }
}

/// End employment, in place of the section (UI spec 2026-12-01 §2).
class _EndEmploymentPane extends StatefulWidget {
  const _EndEmploymentPane({
    required this.api,
    required this.formats,
    required this.person,
    required this.onDone,
  });

  final ApiClient api;
  final DisplayFormats formats;
  final Map<String, dynamic> person;
  final ValueChanged<bool> onDone;

  @override
  State<_EndEmploymentPane> createState() => _EndEmploymentPaneState();
}

class _EndEmploymentPaneState extends State<_EndEmploymentPane> {
  late final _lastDay = TextEditingController(
    text: DateTime.now().toIso8601String().substring(0, 10),
  );
  final _reason = TextEditingController();
  final _note = TextEditingController();
  String _type = 'resigned';
  bool _rehire = true;
  bool _offboarding = true;
  String? _reassignTo;
  List<SearchOption<String>> _people = const [];
  bool _hasReports = false;
  bool _saving = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    final me = widget.person['id'];
    widget.api.get('/hr/people', {'status': 'active', 'per_page': '200'}).then((
      r,
    ) {
      if (!mounted || !r.ok) return;
      final rows = [
        for (final p in (r.data as List? ?? const []))
          if (p is Map) p,
      ];
      setState(() {
        _hasReports = rows.any((p) => p['reports_to_user_id'] == me);
        _people = [
          for (final p in rows)
            if (p['id'] != me)
              SearchOption(value: '${p['id']}', label: '${p['name']}'),
        ];
      });
    });
  }

  @override
  void dispose() {
    _lastDay.dispose();
    _reason.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    setState(() {
      _saving = true;
      _error = null;
    });
    final r = await widget.api
        .post('/hr/people/${widget.person['id']}/end-employment', {
          'last_day': _lastDay.text.trim(),
          'type': _type,
          if (_reason.text.trim().isNotEmpty) 'reason': _reason.text.trim(),
          'rehire': _rehire,
          'reassign_to': ?_reassignTo,
          'start_offboarding': _offboarding,
          if (_note.text.trim().isNotEmpty) 'note': _note.text.trim(),
        });
    if (!mounted) return;
    if (!r.ok) {
      setState(() {
        _saving = false;
        _error = r.reason;
      });
      return;
    }
    widget.onDone(true);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Column(
      key: const ValueKey('hr-end-employment'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            IconButton(
              tooltip: 'Back',
              icon: const Icon(Icons.arrow_back),
              onPressed: () => widget.onDone(false),
            ),
            Text('End employment', style: theme.textTheme.titleMedium),
          ],
        ),
        const SizedBox(height: 12),
        if (_error != null) ...[ErrorNote(_error!), const SizedBox(height: 12)],
        CalendarDayField(
          key: const ValueKey('hr-end-last-day'),
          controller: _lastDay,
          formats: widget.formats,
          label: 'Last day',
          firstDate: DateTime(2000),
          lastDate: DateTime.now().add(const Duration(days: 730)),
        ),
        const SizedBox(height: 16),
        SegmentedButton<String>(
          key: const ValueKey('hr-end-type'),
          segments: const [
            ButtonSegment(value: 'resigned', label: Text('Resigned')),
            ButtonSegment(value: 'let_go', label: Text('Let go')),
            ButtonSegment(
              value: 'contract_ended',
              label: Text('Contract ended'),
            ),
          ],
          selected: {_type},
          onSelectionChanged: (v) => setState(() => _type = v.first),
        ),
        const SizedBox(height: 16),
        TextField(
          key: const ValueKey('hr-end-reason'),
          controller: _reason,
          decoration: const InputDecoration(labelText: 'Reason'),
        ),
        SwitchListTile(
          key: const ValueKey('hr-end-rehire'),
          contentPadding: EdgeInsets.zero,
          title: const Text('Eligible to rehire'),
          value: _rehire,
          onChanged: (v) => setState(() => _rehire = v),
        ),
        if (_hasReports) ...[
          SearchPickerField<String>(
            key: const ValueKey('hr-end-reassign'),
            label: 'Reassign their direct reports to',
            value: _reassignTo,
            options: _people,
            onChanged: (v) => setState(() => _reassignTo = v),
          ),
          const SizedBox(height: 8),
        ],
        SwitchListTile(
          key: const ValueKey('hr-end-offboarding'),
          contentPadding: EdgeInsets.zero,
          title: const Text('Start the offboarding list'),
          value: _offboarding,
          onChanged: (v) => setState(() => _offboarding = v),
        ),
        TextField(
          key: const ValueKey('hr-end-note'),
          controller: _note,
          minLines: 2,
          maxLines: 5,
          decoration: const InputDecoration(labelText: 'Note'),
        ),
        const SizedBox(height: 16),
        Row(
          children: [
            Text('Not saved yet', style: theme.textTheme.bodySmall),
            const Spacer(),
            FilledButton(
              key: const ValueKey('hr-end-save'),
              onPressed: _saving ? null : _save,
              child: const Text('Save'),
            ),
          ],
        ),
      ],
    );
  }
}

/// HR › My Info (design 218, Jose 12-01): everyone's own record, the same
/// band and Vitals as People. HR notes and Access are not shown; their
/// emergency contacts are theirs to keep; everything else is HR's.
class MyInfoTab extends StatelessWidget {
  const MyInfoTab({super.key, required this.api, required this.session});

  final ApiClient api;
  final Session session;

  @override
  Widget build(BuildContext context) {
    final me = session.me;
    if (me == null) return const SizedBox.shrink();
    return _PersonRecord(
      api: api,
      session: session,
      personId: me.id,
      options: AssignmentOptions.none,
      cannotChangeRole: 'HR sets your role.',
      formats: me.display,
      onChanged: () {},
      onOpenOnboarding: (_) {},
      self: true,
    );
  }
}
