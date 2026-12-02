import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/soft_keyboard.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/customers_screen.dart';
import 'package:ezbizi_client/widgets/search_picker.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// The list is not a dead end. The API already knew how to show, edit,
/// deactivate, delete and reassign a customer; these pin the missing face.
void main() {
  // Jose, 2026-10-16: a caller who is only a lead was not found by a
  // Customers search. Leads are their own rows, never mixed in.
  // Suggestion 01a2320e: on a touch screen under 900 wide the list's header
  // floats (NestedScrollView). Paging is the Load more row at the list's end,
  // so it must still be reachable by scrolling and still ask for page 2.
  testWidgets('on a touch Duo-sized screen Load more still fetches page 2', (
    tester,
  ) async {
    final was = hasSoftKeyboard;
    hasSoftKeyboard = () => true;
    addTearDown(() => hasSoftKeyboard = was);
    Map<String, dynamic> row(int i) => {
      ..._alice,
      'id': 'c-p$i',
      'name': 'Paged Customer $i',
      'number': 'C-${2000 + i}',
    };
    final pages = <String>[];
    await _pump(
      tester,
      size: const Size(669, 951),
      onRequest: (request) {
        if (!request.url.path.endsWith('/customers')) return null;
        final page = request.url.queryParameters['page'] ?? '1';
        pages.add(page);
        final rows = page == '2'
            ? [for (var i = 30; i < 45; i++) row(i)]
            : [for (var i = 0; i < 30; i++) row(i)];
        return _json({
          'data': rows,
          'meta': {'total': 45, 'last_page': 2},
        });
      },
    );
    expect(find.byType(NestedScrollView), findsOneWidget);
    final more = find.textContaining('Load more');
    await tester.dragUntilVisible(
      more,
      find.byType(NestedScrollView),
      const Offset(0, -400),
    );
    await tester.pumpAndSettle();
    await tester.tap(more);
    await tester.pumpAndSettle();
    expect(pages, contains('2'));
    await tester.dragUntilVisible(
      find.text('Paged Customer 44'),
      find.byType(NestedScrollView),
      const Offset(0, -400),
    );
    expect(find.text('Paged Customer 44'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('a search shows matching leads as their own rows', (tester) async {
    await _pump(
      tester,
      onRequest: (request) {
        if (request.url.path.endsWith('/customers') &&
            (request.url.queryParameters['search'] ?? '').isNotEmpty) {
          return _json({
            'data': const [],
            'meta': {'total': 0, 'last_page': 1},
            'leads': [
              {
                'id': 'lead-9',
                'name': 'Jordan Price',
                'phone': '+12175550142',
                'email': null,
                'source': 'local_services',
                'source_label': 'LS Call',
                'status': 'New',
                'created_at': DateTime.now().toUtc().toIso8601String(),
              },
            ],
          });
        }
        return null;
      },
    );

    await tester.enterText(
      find.byKey(const ValueKey('tour-customers-search')),
      'Jordan',
    );
    await tester.testTextInput.receiveAction(TextInputAction.search);
    await tester.pumpAndSettle();

    expect(find.byKey(const ValueKey('customers-search-leads')), findsOneWidget);
    expect(find.textContaining('Lead · LS Call · today'), findsOneWidget);
    expect(find.textContaining('Nothing matches'), findsNothing);
  });

  /// A franchise NAME does not identify a franchise: two companies in one
  /// organization may each have a Florida. The tag is what stops somebody
  /// acting on another franchise's customer, so it has to say which.
  testWidgets('the owner tag names the company as well as the franchise', (
    tester,
  ) async {
    await _pump(tester, customers: const [_alice]);

    expect(find.text('Everdoors · Connecticut'), findsOneWidget);
    expect(
      find.text('Connecticut'),
      findsNothing,
      reason: 'The bare franchise name is the ambiguity being fixed.',
    );
  });

  /// A search escapes the view scope on purpose, so any view can be showing
  /// rows from across the organization — the qualifier cannot be conditional
  /// on standing in the organization view.
  testWidgets('the company is named in a franchise view too', (tester) async {
    await _pump(tester, customers: const [_alice], scope: const {
      'type': 'franchise',
      'id': 'fr-1',
      'label': 'Connecticut',
      'path': ['Everdoors', 'Connecticut'],
    });

    expect(find.text('Everdoors · Connecticut'), findsOneWidget);
  });

  // Jose, 2026-10-19: at organization level the list says which company each
  // customer belongs to; with one company selected the column would repeat it.
  testWidgets('a Company column only in the organization view', (tester) async {
    await _pump(tester, customers: const [_alice]);
    expect(find.text('Company'), findsOneWidget);
    expect(find.text('Everdoors'), findsOneWidget);

    await _pump(tester, customers: const [_alice], scope: const {
      'type': 'franchise',
      'id': 'fr-1',
      'label': 'Connecticut',
      'path': ['Everdoors', 'Connecticut'],
    });
    expect(find.text('Company'), findsNothing);
  });

  testWidgets('a server that sends no company still reads as it always did', (
    tester,
  ) async {
    await _pump(tester, customers: const [_aliceWithoutCompany]);

    expect(find.text('Connecticut'), findsOneWidget);
  });

  testWidgets('a long company name shortens the tag rather than the window', (
    tester,
  ) async {
    await _pump(
      tester,
      customers: const [_aliceInALongCompany],
      size: const Size(375, 800),
    );

    expect(tester.takeException(), isNull);
  });

  testWidgets('creating a customer offers a street address', (tester) async {
    await _pump(tester);

    await tester.tap(find.text('Add customer'));
    await tester.pumpAndSettle();

    // Found with the lookup, kept in parts (Jose, 2026-09-30).
    expect(find.text('Find an address'), findsOneWidget);
    expect(find.text('Street'), findsOneWidget);
    expect(find.text('City'), findsOneWidget);
    expect(find.text('ST'), findsOneWidget);
    expect(find.text('ZIP'), findsOneWidget);
  });

  testWidgets('opening a row loads the customer and can deactivate them', (
    tester,
  ) async {
    final paths = <String>[];

    await _pump(
      tester,
      customers: [_alice],
      onRequest: (request) {
        paths.add('${request.method} ${request.url.path}');

        if (request.method == 'PATCH' &&
            request.url.path.endsWith('/customers/c-1')) {
          return _json({
            'data': {..._aliceDetail, 'is_active': false},
          });
        }

        return null;
      },
    );

    await tester.tap(find.text('Alice Roofing'));
    await tester.pumpAndSettle();

    expect(find.textContaining('C-1001'), findsWidgets);

    // Design 196: Company · Branch in the panel's facts grid. Scoped to the
    // fact, because the list row behind the panel reads the same words.
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('fact-Branch')),
        matching: find.text('Everdoors · Connecticut'),
      ),
      findsOneWidget,
    );
    expect(find.text('Find an address'), findsOneWidget);
    expect(find.text('Street'), findsOneWidget);
    expect(find.text('Deactivate'), findsOneWidget);
    expect(find.text('Reassign owner'), findsOneWidget);
    expect(find.text('Delete'), findsOneWidget);

    await tester.ensureVisible(find.text('Deactivate'));
    await tester.tap(find.text('Deactivate'));
    await tester.pumpAndSettle();

    expect(
      paths.any((p) => p == 'PATCH /api/v1/customers/c-1'),
      isTrue,
      reason: 'Deactivate is a save of is_active, not a missing control.',
    );
  });

  // customers.email_opt_out_at had no writer: the record's own switch.
  testWidgets('No marketing email saves at once, and needs customers.edit', (
    tester,
  ) async {
    Map<String, dynamic>? patched;
    await _pump(
      tester,
      customers: [_alice],
      onRequest: (request) {
        if (request.method == 'PATCH' &&
            request.url.path.endsWith('/customers/c-1')) {
          patched = jsonDecode(request.body) as Map<String, dynamic>;
          return _json({
            'data': {..._aliceDetail, 'email_opt_out': true},
          });
        }
        return null;
      },
    );
    await tester.tap(find.text('Alice Roofing'));
    await tester.pumpAndSettle();

    final toggle = find.byKey(const ValueKey('customer-email-opt-out'));
    await tester.ensureVisible(toggle);
    await tester.tap(toggle);
    await tester.pumpAndSettle();
    expect(patched, {'email_opt_out': true});
    expect(tester.widget<SwitchListTile>(toggle).value, isTrue);
  });

  testWidgets('without customers.edit the switch cannot be turned', (
    tester,
  ) async {
    await _pump(
      tester,
      customers: [_alice],
      permissions: const ['customers.view'],
    );
    await tester.tap(find.text('Alice Roofing'));
    await tester.pumpAndSettle();
    final toggle = find.byKey(const ValueKey('customer-email-opt-out'));
    expect(tester.widget<SwitchListTile>(toggle).onChanged, isNull);
  });

  testWidgets('a customer shows every Workiz client number beside ours', (
    tester,
  ) async {
    await _pump(
      tester,
      customers: [
        {..._alice, 'workiz_client_ids': [4512, 4600]},
      ],
      onRequest: (request) => request.url.path.endsWith('/customers/c-1')
          ? _json({
              'data': {..._aliceDetail, 'workiz_client_ids': [4512, 4600]},
            })
          : null,
    );

    expect(find.text('Workiz'), findsOneWidget, reason: 'the column');
    expect(find.text('#4512, #4600'), findsOneWidget);

    await tester.tap(find.text('Alice Roofing'));
    await tester.pumpAndSettle();

    expect(
      find.descendant(
        of: find.byKey(const ValueKey('fact-Workiz')),
        matching: find.text('#4512, #4600'),
      ),
      findsOneWidget,
    );
  });

  testWidgets('with no Workiz client loaded there is no Workiz column', (
    tester,
  ) async {
    // Most organizations have no Workiz: a column of dashes would be dead weight.
    await _pump(tester, customers: [_alice]);

    expect(find.text('Alice Roofing'), findsOneWidget, reason: 'the control');
    expect(find.text('Workiz'), findsNothing);
  });

  testWidgets('delete is refused in a sentence when the role cannot', (
    tester,
  ) async {
    await _pump(
      tester,
      permissions: const ['customers.view', 'customers.create', 'customers.edit'],
      customers: [_alice],
    );

    await tester.tap(find.text('Alice Roofing'));
    await tester.pumpAndSettle();

    expect(
      find.byTooltip(
        'You do not have permission to delete a customer. That is part of a '
        'role rather than of an account, so somebody who can edit roles can '
        'add it to yours.',
      ),
      findsOneWidget,
    );
  });

  /// The sweep, not the create-time check. An import writes duplicates in bulk
  /// and nobody types them, so the only place they can surface is a list
  /// somebody can ask for -- which means the button has to be on the screen
  /// rather than only in the moment after a save.
  testWidgets('the header opens a sweep of duplicates across the organization', (
    tester,
  ) async {
    await _pump(
      tester,
      // 375 wide, because that is the floor the house holds every screen to and
      // a panel is where it breaks first: SidePanel is 440 by default and goes
      // full-width below that, so this is the case where the group header and
      // the owner tag have the least room they will ever have.
      size: const Size(375, 812),
      customers: const [_alice],
      onRequest: (request) {
        if (!request.url.path.endsWith('/customers/duplicates')) return null;

        return _json({
          'mode': 'phone',
          // Truncating, and saying so with a real number. The screen has to
          // print "3" and not the 1 group it was handed, or a person who has
          // seen one duplicate believes they have seen the problem.
          'limited': true,
          'total': 3,
          'data': [
            {
              'by': 'phone',
              'value': '5551234567',
              'customers': [
                {
                  'id': 'c-1',
                  'number': 'C-1',
                  'name': 'Philip Ash',
                  'owning_franchise': {
                    'id': 'f-1',
                    'name': 'Florida',
                    'company': {'id': 'co-1', 'name': 'A-1 Chimney'},
                  },
                },
                {
                  'id': 'c-2',
                  'number': 'C-2',
                  'name': 'Phil Ash',
                  'owning_franchise': {
                    'id': 'f-2',
                    'name': 'New Jersey',
                    'company': {'id': 'co-1', 'name': 'A-1 Chimney'},
                  },
                },
              ],
            },
          ],
        });
      },
    );

    // Design 195: on a phone it is in the search line's ⋯.
    await tester.tap(find.byKey(const ValueKey('data-transfer-more')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Possible duplicates'));
    await tester.pumpAndSettle();

    expect(find.text('Philip Ash (C-1)'), findsOneWidget);
    expect(find.text('Phil Ash (C-2)'), findsOneWidget);

    // The owner tag on both sides, because merging them is a decision about
    // which branch keeps the relationship and not only which row lives.
    expect(find.text('A-1 Chimney · Florida'), findsOneWidget);
    expect(find.text('A-1 Chimney · New Jersey'), findsOneWidget);

    // Said out loud on the screen, every time: nothing here merges anything.
    expect(find.textContaining('Nothing has been merged'), findsOneWidget);

    // And it does not offer the action the server refuses: a duplicate with
    // jobs cannot be removed, so the panel must not say it can.
    expect(find.textContaining('one with jobs cannot'), findsOneWidget);
    expect(find.textContaining('correct or remove one'), findsNothing);

    expect(find.text('Showing 1 of 3.'), findsOneWidget);
  });

  /// "We looked and found none" and "nobody is looking" are different answers,
  /// and an empty panel shows the first for both. The server sends a sentence
  /// for the second; this pins that the screen prints it rather than an
  /// all-clear it has not earned.
  testWidgets('detection switched off says so instead of showing none found', (
    tester,
  ) async {
    await _pump(
      tester,
      customers: const [_alice],
      onRequest: (request) {
        if (!request.url.path.endsWith('/customers/duplicates')) return null;

        return _json({
          'mode': 'off',
          'limited': false,
          'data': const [],
          'message': 'Duplicate detection is switched off for this organization.',
        });
      },
    );

    await tester.tap(find.text('Possible duplicates'));
    await tester.pumpAndSettle();

    expect(
      find.text('Duplicate detection is switched off for this organization.'),
      findsOneWidget,
    );
    expect(find.text('Nothing looks duplicated.'), findsNothing);
  });


  /// A header click asks the SERVER again. The list is paged, so sorting the
  /// rows on screen would sort the fifty that happened to load and nothing
  /// else; the proof that it did not is the query that went out.
  ///
  /// And the date is written in the ORGANIZATION's format. M/D/YYYY is set
  /// here on purpose: the fallback format is YYYY-MM-DD, so a column that
  /// ignored the setting would print 2026-08-10 and this would go red.
  testWidgets('the Created column sorts by asking the server, newest first', (
    tester,
  ) async {
    final sorts = <String>[];

    await _pump(
      tester,
      customers: [
        {..._alice, 'created_at': '2026-08-10T12:00:00Z'},
      ],
      onRequest: (request) {
        final path = request.url.path;

        if (path.endsWith('/me')) {
          return _json({
            'data': {
              ..._me,
              'permissions': const ['customers.view'],
              'display': {'date_format': 'M/D/YYYY'},
            },
          });
        }

        if (path.endsWith('/customers')) {
          final q = request.url.queryParameters;
          sorts.add('${q['sort']} ${q['direction']}');
        }

        return null;
      },
    );

    expect(find.text('8/10/2026'), findsOneWidget);

    // Name order by default, so the letter heading is there.
    expect(sorts.last, 'name asc');
    expect(find.text('A'), findsOneWidget);

    await tester.tap(find.text('Created'));
    await tester.pumpAndSettle();

    // A date starts newest first -- nobody sorts by created to read 2019.
    expect(sorts.last, 'created desc');

    // And the letter heading is gone: "A" over rows ordered by date would be
    // a heading that is true and says nothing.
    expect(find.text('A'), findsNothing);

    await tester.tap(find.text('Created'));
    await tester.pumpAndSettle();

    expect(sorts.last, 'created asc');
  });


  /// A phone has no column headers to click, so the same sort is a picker in
  /// words. It must send the SAME keys the headers do -- a picker that sorted
  /// some other way would give a phone and a desk two different lists.
  testWidgets('on a phone, Sort is a picker that asks the server the same way', (
    tester,
  ) async {
    final sorts = <String>[];

    await _pump(
      tester,
      size: const Size(375, 812),
      customers: [_alice],
      onRequest: (request) {
        if (request.url.path.endsWith('/customers')) {
          final q = request.url.queryParameters;
          sorts.add('${q['sort']} ${q['direction']}');
        }
        return null;
      },
    );

    // Design 195: on a phone the pickers are in Filters.
    await tester.tap(find.byKey(const ValueKey('customers-filters')));
    await tester.pumpAndSettle();
    // The only non-nullable picker on the screen; Show and the franchise
    // picker are String?.
    await tester.tap(find.byType(SearchPickerField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Created, newest first').last);
    await tester.pumpAndSettle();

    expect(sorts.last, 'created desc');
  });

  /// And none on a desk, where the headers already are the control -- two
  /// ways to do one thing, side by side, would each look like it does
  /// something the other does not.
  testWidgets('on a desk the headers sort, and there is no Sort picker', (
    tester,
  ) async {
    await _pump(tester, customers: [_alice]);

    expect(find.text('Sort'), findsNothing);
  });

  /// The rule is "no headers -> the picker", not a width. At a desk, opening a
  /// record turns the table into the sidebar list, which has no headers -- so
  /// the picker has to appear there too, or a docked record leaves no way to
  /// change the sort at all. Found by UI/UX reviewing the phone picker.
  testWidgets('a docked record keeps a Sort picker, because the headers go', (
    tester,
  ) async {
    await _pump(tester, customers: [_alice]);

    expect(find.text('Sort'), findsNothing);

    await tester.tap(find.text('Alice Roofing'));
    await tester.pumpAndSettle();

    expect(find.text('Sort'), findsOneWidget);
  });

  // UI queue 174 (Jose 2026-11-03: newsletters and automations "by tag").
  // The Tags cell is ~95 px at this size: two pills there were the empty grey
  // ovals seen in the 11-03 video, so a narrow cell shows one, then +N.
  testWidgets('a narrow row shows one tag, then +N', (tester) async {
    await _pump(tester, customers: [
      {..._alice, 'tags': ['VIP', 'Annual sweep', 'Referral', 'Gas']},
    ]);

    expect(find.text('VIP'), findsOneWidget);
    expect(find.text('Annual sweep'), findsNothing);
    expect(find.text('+3'), findsOneWidget);
  });

  testWidgets('the Tag picker filters the list with tag=', (tester) async {
    final tags = <String?>[];
    await _pump(
      tester,
      customers: [
        {..._alice, 'tags': ['VIP']},
      ],
      onRequest: (request) {
        if (request.method == 'GET' && request.url.path.endsWith('/customers')) {
          tags.add(request.url.queryParameters['tag']);
        }
        return null;
      },
    );

    await tester.tap(find.byKey(const ValueKey('customers-tag-filter')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('VIP').last);
    await tester.pumpAndSettle();

    expect(tags.last, 'VIP');
  });

  testWidgets('the Tag picker offers the organization tags, most used first', (
    tester,
  ) async {
    await _pump(
      tester,
      customers: [_alice],
      onRequest: (request) => request.url.path.endsWith('/customers/tags')
          ? _json({
              'data': [
                {'tag': 'Annual sweep', 'customers': 40},
                {'tag': 'VIP', 'customers': 12},
              ],
            })
          : null,
    );

    await tester.tap(find.byKey(const ValueKey('customers-tag-filter')));
    await tester.pumpAndSettle();

    final sweep = tester.getTopLeft(find.text('Annual sweep').last).dy;
    final vip = tester.getTopLeft(find.text('VIP').last).dy;
    expect(sweep, lessThan(vip));
  });

  testWidgets('adding and removing a tag sends the whole list', (tester) async {
    final bodies = <Object?>[];
    var current = <String>['VIP'];
    await _pump(
      tester,
      customers: [_alice],
      onRequest: (request) {
        final path = request.url.path;
        if (path.endsWith('/customers/c-1') && request.method == 'PATCH') {
          final body = jsonDecode(request.body) as Map<String, dynamic>;
          bodies.add(body);
          current = List<String>.from(body['tags'] as List);
          return _json({
            'data': {..._aliceDetail, 'tags': current},
          });
        }
        if (path.endsWith('/customers/c-1')) {
          return _json({
            'data': {..._aliceDetail, 'tags': current},
          });
        }
        return null;
      },
    );

    await tester.tap(find.text('Alice Roofing'));
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const ValueKey('customer-tag-add')));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('customer-tag-input')),
      'Gas fireplace',
    );
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await tester.pumpAndSettle();

    expect(bodies.last, {
      'tags': ['VIP', 'Gas fireplace'],
    });

    final remove = find.descendant(
      of: find.byKey(const ValueKey('customer-tag-VIP')),
      matching: find.byType(Icon),
    );
    await tester.tap(remove);
    await tester.pumpAndSettle();

    expect(bodies.last, {
      'tags': ['Gas fireplace'],
    });
  });
}

const _alice = {
  'id': 'c-1',
  'name': 'Alice Roofing',
  'number': 'C-1001',
  'email': 'alice@example.com',
  'phone': '203-555-0100',
  'is_active': true,
  'jobs_count': 0,
  'owning_franchise': {
    'id': 'fr-1',
    'name': 'Connecticut',
    'company': {'id': 'co-1', 'name': 'Everdoors'},
  },
};

/// The same customer from a server that does not send the company yet.
///
/// Written out rather than spread over [_alice]: a const map cannot override a
/// key it already has, and the whole point of this fixture is the one key.
const _aliceWithoutCompany = {
  'id': 'c-1',
  'name': 'Alice Roofing',
  'number': 'C-1001',
  'email': 'alice@example.com',
  'phone': '203-555-0100',
  'is_active': true,
  'jobs_count': 0,
  'owning_franchise': {'id': 'fr-1', 'name': 'Connecticut'},
};

/// A long company name, to prove the tag shortens rather than shoving the row
/// off the edge of a phone.
const _aliceInALongCompany = {
  'id': 'c-1',
  'name': 'Alice Roofing',
  'number': 'C-1001',
  'email': 'alice@example.com',
  'phone': '203-555-0100',
  'is_active': true,
  'jobs_count': 0,
  'owning_franchise': {
    'id': 'fr-1',
    'name': 'Connecticut',
    'company': {
      'id': 'co-1',
      'name': 'A-1 Chimney Sweep and Masonry Restoration Incorporated',
    },
  },
};

const _aliceDetail = {
  ..._alice,
  'address': {
    'line1': '12 Oak St',
    'line2': null,
    'city': 'Hartford',
    'state': 'CT',
    'postal_code': '06103',
  },
  'notes': null,
};

Future<void> _pump(
  WidgetTester tester, {
  List<String> permissions = const [
    'customers.view',
    'customers.create',
    'customers.edit',
    'customers.delete',
  ],
  List<Map<String, dynamic>> customers = const [],
  http.Response? Function(http.Request request)? onRequest,
  Map<String, Object?>? scope,
  Size size = const Size(1280, 900),
}) async {
  tester.view.physicalSize = size;
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);

  final api = ApiClient(
    client: MockClient((request) async {
      final override = onRequest?.call(request);
      if (override != null) return override;

      final path = request.url.path;

      if (path.endsWith('/me')) {
        return _json({
          'data': {..._me, 'permissions': permissions, 'scope': scope ?? _me['scope']},
        });
      }

      if (path.endsWith('/exports')) {
        return _json({
          'resources': [
            {
              'key': 'customers',
              'label': 'Customers',
              'columns': ['number', 'name'],
              'importable': true,
              'import_permission': 'customers.create',
              'import_columns': ['number', 'name', 'email'],
            },
          ],
          'organization': {
            'export_refusal': null,
            'inventory_refusal': null,
          },
        });
      }

      if (path.endsWith('/customers/tags')) {
        return _json({'data': const []});
      }

      if (path.endsWith('/customers/c-1')) {
        return _json({'data': _aliceDetail});
      }

      if (path.endsWith('/customers')) {
        return _json({
          'data': customers,
          'meta': {'total': customers.length, 'last_page': 1},
        });
      }

      return _json({'message': 'Nothing stubbed for $path.'}, 500);
    }),
  );

  final session = Session(api);
  await tester.runAsync(() => session.adopt('tok'));
  expect(session.signedIn, isTrue);

  await tester.pumpWidget(
    MaterialApp(
      theme: EzBiziTheme.light(),
      home: Scaffold(body: CustomersScreen(api: api, session: session)),
    ),
  );
  await tester.pumpAndSettle();
}

http.Response _json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: const {'content-type': 'application/json'},
);

const _me = {
  'id': 'u-1',
  'name': 'Jose',
  'email': 'jose@example.com',
  'role': {'name': 'Manager'},
  'has_avatar': false,
  'preferences': <String, dynamic>{},
  'organization': {
    'id': 'org-1',
    'name': 'Everdoors',
    'franchise_label': 'Franchise',
    'is_read_only': false,
  },
  'scope': {
    'type': 'organization',
    'id': 'org-1',
    'label': 'Everdoors',
    'path': ['Everdoors'],
  },
  'companies': <dynamic>[],
  'franchises': [
    {'id': 'fr-1', 'name': 'Connecticut', 'company_id': 'co-1'},
  ],
};
