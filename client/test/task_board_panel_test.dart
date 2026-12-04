import 'dart:math';
import 'dart:convert';
import 'dart:io';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/device_key_store_io.dart' as store;
import 'package:ezbizi_client/core/deep_links.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/task_board_screen.dart';
import 'package:ezbizi_client/widgets/range_calendar.dart';
import 'package:ezbizi_client/widgets/formatted_notes.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/gestures.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// The task panel (Jose, 2026-11-16): "there doesnt seem to be a save
/// button … all fields are different sizes, all pickers the same it's a
/// mess". Option A of docs/previews/task-panel.html: every change saves
/// itself and the header says so; one form, every box one width and height;
/// the timeline a range box that opens its calendar only when tapped.
void main() {
  setUp(() {
    store.debugStoreDirOverride = Directory.systemTemp.createTempSync('tbp');
  });
  tearDown(() => store.debugStoreDirOverride = null);

  /// Every request, GETs too, in the order sent.
  late List<(String, String, Object?)> log;
  late Map<String, dynamic> task;

  /// The next task PATCH is refused with this message.
  String? refuseNext;

  http.Response json(Object body, [int code = 200]) => http.Response(
    jsonEncode(body),
    code,
    headers: const {'content-type': 'application/json'},
  );

  String? textValue;
  int unread = 0;
  List<dynamic> thread = const [];

  ApiClient fakeServer() {
    log = [];
    refuseNext = null;
    task = {
      'id': 't1',
      'board_id': 'b-1',
      'group_id': 'g1',
      'parent_task_id': null,
      'title': 'Video retake',
      // Open: a done task folds away under its group.
      'status_id': 's-new',
      'owner': {'id': 'u-1', 'name': 'Jose Luis Demasi'},
      'owners': [
        {'id': 'u-1', 'name': 'Jose Luis Demasi'},
      ],
      'created_by': {'type': 'user', 'id': 'u-2', 'label': 'Shoval Ohayon'},
      'created_at': '2026-11-06T19:54:00+00:00',
      'due_on': '2099-11-16',
      'about': null,
      'updates_count': unread,
      'unread_notes': unread,
      'values': {
        'c-time': {'from': '2099-11-10', 'to': '2099-11-16'},
        'c-text': textValue,
        'c-cat': null,
      },
    };

    return ApiClient(
      client: MockClient((request) async {
        final path = request.url.path.replaceFirst('/api/v1', '');
        final body = request.body.isEmpty ? null : jsonDecode(request.body);
        log.add((request.method, path, body));
        if (path.endsWith('/me')) {
          return json({
            'data': {
              'id': 'u-1',
              'name': 'Jose Luis Demasi',
              'email': 'jose@example.test',
              'permissions': ['tasks.view', 'tasks.edit'],
              'modules': <dynamic>[],
              'preferences': {
                'help.tours_seen': {'tasks': 99},
              },
              'organization': {
                'id': 'org-1',
                'name': 'Northside',
                'franchise_label': 'Franchise',
                'is_read_only': false,
              },
              'companies': <dynamic>[],
              'franchises': <dynamic>[],
            },
          });
        }
        if (path == '/task-boards') {
          return json({
            'data': [
              {
                'id': 'b-1',
                'kind': 'franchise',
                'name': 'Lakeview',
                'company_id': 'c-1',
                'company_name': 'Northside Chimney',
                'open_for_me': 1,
                'can_edit': true,
              },
            ],
          });
        }
        if (path == '/task-boards/b-1') {
          return json({
            'data': {
              'id': 'b-1',
              'kind': 'franchise',
              'name': 'Lakeview',
              'can_edit': true,
              'builtin_columns': {
                'creator': {'label': 'Owner', 'visible': true},
                'owner': {'label': 'Assigned', 'visible': true},
                'status': {'label': 'Status', 'visible': true},
                'due': {'label': 'Due', 'visible': true},
              },
              'assignable': [
                {'id': 'u-1', 'name': 'Jose Luis Demasi'},
                {'id': 'u-2', 'name': 'Shoval Ohayon'},
              ],
              'statuses': [
                {
                  'id': 's-new',
                  'name': 'Not started',
                  'colour': '#8E9BA3',
                  'is_done': false,
                  'position': 0,
                },
                {
                  'id': 's-done',
                  'name': 'Done - Pending Review',
                  'colour': '#2F9A4C',
                  'is_done': true,
                  'position': 1,
                },
              ],
              'columns': [
                {
                  'id': 'c-time',
                  'name': 'Timeline',
                  'type': 'timeline',
                  'position': 0,
                  'hidden': false,
                  'settings': <String, dynamic>{},
                },
                {
                  'id': 'c-text',
                  'name': 'Text',
                  'type': 'text',
                  'position': 1,
                  'hidden': false,
                  'settings': <String, dynamic>{},
                },
                {
                  'id': 'c-cat',
                  'name': 'Category',
                  'type': 'dropdown',
                  'position': 2,
                  'hidden': false,
                  'settings': {
                    'options': [
                      {'id': 'o-1', 'label': 'Video', 'colour': '#579BFC'},
                    ],
                  },
                },
              ],
              'groups': [
                {
                  'id': 'g1',
                  'name': 'Open Tasks',
                  'colour': '#579BFC',
                  'position': 0,
                },
              ],
              'tasks': [task],
            },
          });
        }
        if (path.endsWith('/follow')) {
          return json({
            'data': {'following': true},
          });
        }
        if (path.endsWith('/check')) {
          return json({
            'data': {'id': 'u1', 'body': 'Steps\n☑ Order the liner'},
          });
        }
        if (path.endsWith('/like')) {
          return json({
            'data': {'likes': 1, 'liked': true},
          });
        }
        if (path == '/task-boards/b-1/search') {
          // Natalie 11-24: a task the board has not loaded.
          return json({
            'data': [
              if (request.url.queryParameters['q'] == 'harbor')
                {...task, 'id': 't9', 'title': 'Harbor deck'},
            ],
          });
        }
        if (path == '/tasks/t1' && request.method == 'PATCH') {
          // On the wire long enough for "Saving…" to be seen.
          await Future<void>.delayed(const Duration(milliseconds: 200));
          if (refuseNext case final String why) {
            refuseNext = null;
            return json({'message': why}, 422);
          }
          final m = (body as Map).cast<String, dynamic>();
          if (m['title'] is String) task['title'] = m['title'];
          if (m['values'] is Map) {
            task['values'] = {
              ...(task['values'] as Map),
              ...(m['values'] as Map),
            };
          }
          return json({'data': task});
        }
        if (path == '/tasks/t9') {
          // Off the loaded page (Ranya 12-03).
          return json({
            'data': {
              ...task,
              'id': 't9',
              'title': 'Rich Bunt',
              'updates': thread,
            },
          });
        }
        if (path == '/tasks/t1') {
          return json({
            'data': {...task, 'updates': thread},
          });
        }
        if (path == '/tasks/t1/reminders' && request.method == 'GET') {
          return json({
            'data': [
              {
                'id': 'r1',
                'remind_at': '2099-01-05T14:30:00Z',
                'note': 'Call the supplier',
                'sent_at': null,
              },
              {
                'id': 'r0',
                'remind_at': '2026-01-05T14:30:00Z',
                'note': 'Rung already',
                'sent_at': '2026-01-05T14:30:10Z',
              },
            ],
          });
        }
        return json({'data': <dynamic>[]});
      }),
    );
  }

  Future<void> pump(WidgetTester tester, {double width = 1700}) async {
    tester.view.physicalSize = Size(width, 1400);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    final api = fakeServer();
    final session = Session(api);
    await session.adopt('tok');
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: TaskBoardScreen(api: api, session: session),
        ),
      ),
    );
    await tester.pumpAndSettle();
    final open = find.byKey(const ValueKey('task-open-t1'));
    if (open.evaluate().isNotEmpty) {
      await tester.ensureVisible(open);
      await tester.pumpAndSettle();
      await tester.tap(open);
    } else {
      await tester.tap(find.text('Video retake').first); // a phone card
    }
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('task-panel-title')), findsOneWidget);
  }

  List<(String, String, Object?)> patches() => [
    for (final e in log)
      if (e.$1 == 'PATCH') e,
  ];

  /// Past the server's 200 ms, and every frame after. Twice: a docked
  /// panel (design 200) saves in the frame that removes it, so its save's
  /// 200 ms start a frame after the close.
  Future<void> settle(WidgetTester tester) async {
    await tester.pump(const Duration(milliseconds: 300));
    await tester.pump(const Duration(milliseconds: 300));
    await tester.pumpAndSettle();
  }

  Finder title() => find.byKey(const Key('task-panel-title'));

  String? saveState(WidgetTester tester) {
    final pill = find.byKey(const Key('task-panel-save-state'));
    if (pill.evaluate().isEmpty) return null;
    return tester
        .widgetList<Text>(
          find.descendant(of: pill, matching: find.byType(Text)),
        )
        .map((t) => t.data)
        .join();
  }

  testWidgets(
    'Jose 11-24: folding the boards tree or the main sidebar only '
    'changes widths: one page colour, the whole toolbar, a rail on its line',
    (tester) async {
      // Main sidebar open (~240) or folded (~64), at 1366 and 1920.
      for (final w in [1366 - 240.0, 1366 - 64.0, 1920 - 240.0, 1920 - 64.0]) {
        for (final folded in [false, true]) {
          tester.view.physicalSize = Size(w, 900);
          tester.view.devicePixelRatio = 1.0;
          addTearDown(tester.view.reset);
          final api = fakeServer();
          final session = Session(api);
          await session.adopt('tok');
          await tester.pumpWidget(
            MaterialApp(
              theme: EzBiziTheme.light(),
              home: Scaffold(
                body: TaskBoardScreen(api: api, session: session),
              ),
            ),
          );
          await tester.pumpAndSettle();
          final isFolded = find
              .byKey(const Key('tasks-boards-expand'))
              .evaluate()
              .isNotEmpty;
          if (isFolded != folded) {
            await tester.tap(
              find.byKey(
                Key(folded ? 'tasks-boards-collapse' : 'tasks-boards-expand'),
              ),
            );
            await tester.pumpAndSettle();
          }
          final at = '$w folded=$folded';
          // The page colour sits behind the toolbar too, so no band above it.
          final page = tester.getRect(
            find.byKey(const Key('tasks-board-page')),
          );
          final bar = tester.getRect(
            find.byKey(const Key('tasks-toolbar-line')),
          );
          expect(page.top, lessThanOrEqualTo(bar.top), reason: at);
          expect(page.right, w, reason: at);
          // The toolbar's right end stays: the More menu, inside the screen.
          final more = tester.getRect(find.byKey(const Key('board-menu')));
          expect(more.right, lessThanOrEqualTo(w), reason: at);
          if (folded) {
            final rail = tester.getRect(
              find.byKey(const Key('tasks-boards-expand')),
            );
            expect(
              (rail.center.dy - more.center.dy).abs(),
              lessThan(8),
              reason: at,
            );
          }
          expect(tester.takeException(), isNull, reason: at);
        }
      }
    },
  );

  testWidgets('a title typed and the panel closed is saved, before the '
      'board reads again', (tester) async {
    await pump(tester);
    await tester.enterText(title(), 'Video for rescheduling');
    // No Enter, no pause: straight to the close button.
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);

    expect(patches().single.$3, {'title': 'Video for rescheduling'});
    final saved = log.indexWhere((e) => e.$1 == 'PATCH');
    final reread = log.lastIndexWhere((e) => e.$2 == '/task-boards/b-1');
    expect(reread, greaterThan(saved));
    expect(find.text('Video for rescheduling'), findsWidgets);
  });

  testWidgets('a pause in typing saves, and the header says Saving… then '
      'Saved ✓', (tester) async {
    await pump(tester);
    expect(saveState(tester), isNull);

    await tester.enterText(title(), 'Video, rescheduled');
    await tester.pump(const Duration(milliseconds: 950));
    expect(saveState(tester), 'Saving…');
    await settle(tester);
    expect(patches().single.$3, {'title': 'Video, rescheduled'});
    expect(saveState(tester), 'Saved ✓');

    // Enter after the pause sends nothing new: one change, one save.
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await settle(tester);
    expect(patches(), hasLength(1));
  });

  testWidgets('a failed save says so, keeps what was typed, and Retry '
      'saves it', (tester) async {
    await pump(tester);
    refuseNext = 'No connection.';
    await tester.enterText(title(), 'Video v2');
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await settle(tester);

    expect(saveState(tester), 'Not saved');
    expect(find.byKey(const Key('task-panel-error')), findsOneWidget);
    expect(find.textContaining('No connection.'), findsOneWidget);
    expect(tester.widget<TextField>(title()).controller!.text, 'Video v2');

    await tester.tap(find.byKey(const Key('task-panel-retry')));
    await settle(tester);
    expect(patches().last.$3, {'title': 'Video v2'});
    expect(saveState(tester), 'Saved ✓');
    expect(find.byKey(const Key('task-panel-error')), findsNothing);
  });

  for (final width in [1700.0, 390.0]) {
    testWidgets('every field box is one width and one height ($width)', (
      tester,
    ) async {
      await pump(tester, width: width);
      final boxes = [
        'task-panel-title',
        'task-panel-status',
        'task-panel-creator',
        'task-panel-owner',
        'task-panel-owner-add',
        'task-panel-due',
      ].map((k) => find.byKey(Key(k)));
      final columns = [
        'c-time',
        'c-text',
        'c-cat',
      ].map((c) => find.byKey(ValueKey('column-editor-$c')));
      final rects = [
        for (final f in [...boxes, ...columns]) tester.getRect(f),
      ];
      expect(rects, hasLength(9));
      expect({for (final r in rects) r.width}, hasLength(1));
      expect(
        {for (final r in rects) r.height},
        {44.0},
        reason: [for (final r in rects) r.height].toString(),
      );
      expect({for (final r in rects) r.left}, hasLength(1));
      // The label sits above its box on a phone, and in the docked panel at
      // its narrower default (Kimberly 11-25); beside it once dragged wide.
      final label = tester.getRect(find.text('Timeline').last);
      final box = tester.getRect(
        find.byKey(const ValueKey('column-editor-c-time')),
      );
      expect(label.bottom, lessThanOrEqualTo(box.top));
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the timeline is a range box until tapped; two days picked '
      'save the range', (tester) async {
    await pump(tester);
    final box = find.byKey(const ValueKey('column-editor-c-time'));
    expect(find.byType(RangeCalendar), findsNothing);
    expect(
      find.descendant(of: box, matching: find.text('Nov 10 – Nov 16, 2099')),
      findsOneWidget,
    );

    await tester.tap(box);
    await settle(tester);
    expect(find.byType(RangeCalendar), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('range-day-2099-11-12')));
    await settle(tester);
    await tester.tap(find.byKey(const ValueKey('range-day-2099-11-20')));
    await settle(tester);
    expect(patches().last.$3, {
      'values': {
        'c-time': {'from': '2099-11-12', 'to': '2099-11-20'},
      },
    });
    await tester.tap(find.byKey(const Key('range-done')));
    await settle(tester);
    expect(find.byType(RangeCalendar), findsNothing);
  });

  testWidgets('a text column saves after a pause, and what is still typed '
      'saves when the panel closes', (tester) async {
    await pump(tester);
    final text = find.byKey(const ValueKey('column-editor-c-text'));
    await tester.enterText(text, 'Script ready');
    await tester.pump(const Duration(seconds: 1));
    await settle(tester);
    expect(patches().last.$3, {
      'values': {'c-text': 'Script ready'},
    });
    // The saved value coming back keeps the box, and the words in it.
    await tester.enterText(text, 'Script ready, needs a voice-over');
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    expect(patches().last.$3, {
      'values': {'c-text': 'Script ready, needs a voice-over'},
    });
    expect(patches(), hasLength(2));
  });

  // Design 200 (Jose 11-20, Monday side by side).
  Border? shadeBorder(WidgetTester tester) {
    final box = tester.widget<DecoratedBox>(
      find
          .descendant(
            of: find.byKey(const ValueKey('task-shade-t1')),
            matching: find.byType(DecoratedBox),
          )
          .first,
    );
    return (box.decoration as BoxDecoration).border as Border?;
  }

  testWidgets('design 200: a clicked task turns blue and its panel docks '
      'beside the live board; ✕ clears both', (tester) async {
    await pump(tester);

    expect(find.byKey(const Key('task-dock')), findsOneWidget);
    expect(shadeBorder(tester), isNotNull, reason: 'selected: a blue edge');
    // No scrim: the board stays live beside the panel.
    expect(find.byKey(const ValueKey('task-t1')).hitTestable(), findsOneWidget);

    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    expect(find.byKey(const Key('task-dock')), findsNothing);
    expect(shadeBorder(tester), isNull);
  });

  testWidgets('Kimberly 11-25: the docked panel opens narrower, its edge '
      'drags within limits, and the width is kept as a preference', (
    tester,
  ) async {
    await pump(tester);
    final dock = find.byKey(const Key('task-dock'));
    expect(tester.getSize(dock).width, 380);

    await tester.drag(
      find.byKey(const Key('task-dock-edge')),
      const Offset(-200, 0),
    );
    await tester.pumpAndSettle();
    expect(tester.getSize(dock).width, 580, reason: 'dragged left: wider');
    expect(
      log.any(
        (e) =>
            e.$1 == 'PATCH' &&
            e.$2 == '/me/preferences' &&
            '${e.$3}'.contains('task_board.panel_width'),
      ),
      isTrue,
    );

    await tester.drag(
      find.byKey(const Key('task-dock-edge')),
      const Offset(2000, 0),
    );
    await tester.pumpAndSettle();
    expect(tester.getSize(dock).width, 320, reason: 'never narrower than 320');
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('Adeline 11-25: Ctrl+A, Ctrl+C and Ctrl+V work in a cell '
      'editor on the board', (tester) async {
    textValue = '400596049';
    addTearDown(() => textValue = null);
    String? copied;
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied = (call.arguments as Map)['text'] as String?;
        }
        if (call.method == 'Clipboard.getData') return {'text': '123'};
        if (call.method == 'Clipboard.hasStrings') return {'value': true};
        return null;
      },
    );
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        SystemChannels.platform,
        null,
      ),
    );
    await pump(tester);
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    final cell = find.byKey(const ValueKey('column-cell-edit-c-text')).first;
    await tester.tap(cell);
    await tester.pumpAndSettle();
    final field = find.descendant(
      of: find.byKey(const Key('cell-card')),
      matching: find.byType(EditableText),
    );
    expect(field, findsOneWidget);
    await tester.sendKeyDownEvent(LogicalKeyboardKey.control);
    await tester.sendKeyEvent(LogicalKeyboardKey.keyA);
    await tester.sendKeyEvent(LogicalKeyboardKey.keyC);
    await tester.sendKeyUpEvent(LogicalKeyboardKey.control);
    await tester.pump();
    expect(copied, '400596049');
    await tester.sendKeyDownEvent(LogicalKeyboardKey.control);
    await tester.sendKeyEvent(LogicalKeyboardKey.keyV);
    await tester.sendKeyUpEvent(LogicalKeyboardKey.control);
    await tester.pumpAndSettle();
    expect(tester.widget<EditableText>(field).controller.text, '123');

    // The right-click menu inside the box is the text's own: Cut, Copy, Paste
    // (as on Windows, Adeline's).
    debugDefaultTargetPlatformOverride = TargetPlatform.windows;
    addTearDown(() => debugDefaultTargetPlatformOverride = null);
    await tester.tapAt(
      tester.getCenter(field),
      buttons: kSecondaryButton,
      kind: PointerDeviceKind.mouse,
    );
    await tester.pumpAndSettle();
    expect(find.text('Filter by this value'), findsNothing);
    expect(find.text('Paste'), findsOneWidget);
    debugDefaultTargetPlatformOverride = null;
  });

  testWidgets('the Updates cell opens the thread alone; the row opens the '
      'whole form (Jose 11-23)', (tester) async {
    for (final width in [1700.0, 1000.0]) {
      await pump(tester, width: width);
      if (width > 1100) {
        await tester.tap(find.byTooltip('Close Lakeview'));
      } else {
        Navigator.of(tester.element(title())).pop();
      }
      await settle(tester);
      final cell = find.byKey(const ValueKey('task-updates-cell-t1'));
      // At 1000 px the column is scrolled off to the right: its tap, direct.
      if (width > 1100) {
        await tester.ensureVisible(cell);
        await tester.tap(cell);
      } else {
        tester.widget<InkWell>(cell).onTap!();
      }
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('task-panel-updates-only')), findsOneWidget);
      expect(find.text('Post update'), findsOneWidget);
      expect(title(), findsNothing, reason: 'no form fields ($width)');
      expect(find.byKey(const Key('task-activity')), findsNothing);
    }
  });

  testWidgets('Updates sits right after the name, before every other '
      'column (Jose 11-23)', (tester) async {
    await pump(tester);
    final name = tester.getRect(find.byKey(const ValueKey('task-open-t1')));
    final updates = tester.getRect(
      find.byKey(const ValueKey('task-updates-cell-t1')),
    );
    final status = tester.getRect(find.byKey(const ValueKey('task-status-t1')));
    expect(updates.left, greaterThan(name.right));
    expect(updates.left, lessThan(status.left), reason: 'before Status');
  });

  testWidgets('every row has the Monday grey rule above it (Jose 11-23, '
      'row 37)', (tester) async {
    await pump(tester);
    final box = tester.widget<DecoratedBox>(
      find
          .ancestor(
            of: find.byKey(const ValueKey('task-t1')),
            matching: find.byType(DecoratedBox),
          )
          .first,
    );
    final top = ((box.decoration as BoxDecoration).border! as Border).top;
    expect(top.color, const Color(0xFFD0D4E4));
  });

  testWidgets('clicking the name edits it in the same card as every cell; '
      'Enter saves, Esc cancels (Jose 11-24, row 40)', (tester) async {
    await pump(tester, width: 1700);
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    final name = find.byKey(const ValueKey('task-name-t1'));
    await tester.tap(name);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('cell-card')), findsOneWidget);
    expect(find.byTooltip('Close Lakeview'), findsNothing, reason: 'no panel');

    await tester.enterText(find.byType(EditableText).last, 'Gutter guard');
    await tester.sendKeyEvent(LogicalKeyboardKey.escape);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('cell-card')), findsNothing);
    expect(log.where((e) => e.$1 == 'PATCH'), isEmpty, reason: 'Esc');

    await tester.tap(name);
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(EditableText).last, 'Gutter guard');
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await tester.pumpAndSettle();
    expect(
      log.where((e) => e.$1 == 'PATCH' && e.$2 == '/tasks/t1').map((e) => e.$3),
      [
        {'title': 'Gutter guard'},
      ],
    );
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('the board and its panel are in Figtree, the Monday font '
      '(row 42)', (tester) async {
    await pump(tester);
    for (final k in ['task-name-t1', 'task-panel-title']) {
      final at = tester.element(find.byKey(Key(k)).first);
      expect(
        Theme.of(at).textTheme.bodyMedium?.fontFamily,
        'Figtree',
        reason: k,
      );
    }
  });

  testWidgets('a cancelled drag leaves the row at full colour (Jose 11-23, '
      'row 39)', (tester) async {
    await pump(tester);
    final handle = find.byKey(const ValueKey('task-drag-t1'));
    await tester.ensureVisible(handle);
    final g = await tester.startGesture(tester.getCenter(handle));
    await g.moveBy(const Offset(0, 30));
    await tester.pump(const Duration(milliseconds: 50));
    await g.moveBy(const Offset(0, -30)); // back over its own place
    await tester.pump();
    final shade = find.byKey(const ValueKey('task-shade-t1'));
    expect((tester.widget(shade) as dynamic).ghost, isTrue, reason: 'lifted');
    await g.up();
    await tester.pumpAndSettle();
    expect((tester.widget(shade) as dynamic).ghost, isFalse);
  });

  testWidgets('design 200: under 1100 px the panel still opens over the '
      'board', (tester) async {
    await pump(tester, width: 1000);
    expect(find.byKey(const Key('task-dock')), findsNothing);
    expect(find.byKey(const Key('task-panel-title')), findsOneWidget);
  });

  testWidgets('design 200: dragging a group folds every group, and they open '
      'again on release', (tester) async {
    await pump(tester);
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    expect(find.byKey(const ValueKey('task-t1')), findsOneWidget);

    final handle = find.byKey(const ValueKey('group-drag-g1'));
    final g = await tester.startGesture(tester.getCenter(handle));
    await tester.pump(const Duration(milliseconds: 50));
    await g.moveBy(const Offset(0, 40));
    await tester.pump();
    expect(find.byKey(const ValueKey('task-t1')), findsNothing);

    await g.up();
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('task-t1')), findsOneWidget);
  });

  testWidgets('search finds any column, a number by its digits, and asks '
      'the server for tasks not loaded (Natalie 11-24)', (tester) async {
    textValue = 'Job 600-025-660';
    addTearDown(() => textValue = null);
    await pump(tester);
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    final box = find.descendant(
      of: find.byKey(const Key('tasks-search')),
      matching: find.byType(TextField),
    );
    Future<void> search(String q) async {
      await tester.enterText(box, q);
      await tester.pump(const Duration(milliseconds: 400));
      await tester.pumpAndSettle();
    }

    await search('600025660');
    expect(find.byKey(const ValueKey('task-t1')), findsOneWidget);
    await search('025-660');
    expect(find.byKey(const ValueKey('task-t1')), findsOneWidget);
    await search('9999999');
    expect(find.byKey(const ValueKey('task-t1')), findsNothing);
    await search('harbor');
    expect(find.byKey(const ValueKey('task-t9')), findsOneWidget);
  });

  testWidgets('Jonathan 12-04: a search, a task opened and closed: the rows '
      'stay as the search shows them', (tester) async {
    await pump(tester);
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    final box = find.descendant(
      of: find.byKey(const Key('tasks-search')),
      matching: find.byType(TextField),
    );
    await tester.enterText(box, 'harbor');
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('task-open-t9')));
    await settle(tester);
    expect(find.byKey(const Key('task-dock')), findsOneWidget);
    await tester.tap(find.byTooltip(RegExp(r'^Close ')).last);
    await settle(tester);
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('task-dock')), findsNothing);
    expect(find.byKey(const ValueKey('task-t9')), findsOneWidget);
  });

  testWidgets('row 37: a visible rule under every row, painted over the '
      'row fill so no cell hides it, in light and dark', (tester) async {
    await pump(tester);
    // The rule paints over the row (foreground), so no fill hides it.
    final rule = EzBiziTheme.boardRowLine(
      tester.element(find.byType(TaskBoardScreen)),
    );
    expect(
      find.byWidgetPredicate(
        (w) =>
            w is DecoratedBox &&
            w.position == DecorationPosition.foreground &&
            (w.decoration as BoxDecoration?)?.border?.top.color == rule,
      ),
      findsWidgets,
    );
    // A status label stops short of the rule at both edges, so two rows of
    // one colour show the row between them (desk 11-24).
    final row = tester.getRect(find.byKey(const ValueKey('task-t1')));
    final fill = tester.getRect(
      find
          .ancestor(
            of: find.byKey(const ValueKey('task-status-t1')),
            matching: find.byType(ColoredBox),
          )
          .first,
    );
    expect(fill.top, greaterThanOrEqualTo(row.top + 1));
    expect(fill.bottom, lessThanOrEqualTo(row.bottom - 1));
    double ratio(Color a, Color b) {
      final (x, y) = (a.computeLuminance(), b.computeLuminance());
      return (max(x, y) + 0.05) / (min(x, y) + 0.05);
    }

    for (final b in Brightness.values) {
      await tester.pumpWidget(
        MaterialApp(
          theme: ThemeData(brightness: b),
          home: Builder(
            builder: (context) {
              expect(
                ratio(
                  EzBiziTheme.boardRowLine(context),
                  EzBiziTheme.boardRow(context),
                ),
                greaterThanOrEqualTo(1.3),
                reason: '$b',
              );
              return const SizedBox();
            },
          ),
        ),
      );
    }
  });

  testWidgets('Adeline 11-24: opening a task clears its red unread count at '
      'once and tells the server', (tester) async {
    unread = 2;
    addTearDown(() => unread = 0);
    await pump(tester);
    expect(
      log.where((e) => e.$1 == 'POST' && e.$2 == '/note-reads'),
      isNotEmpty,
    );
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('task-unread-t1')),
        matching: find.byType(Badge),
      ),
      findsNothing,
    );
    // Jose 11-24: read, it shows the plain total; never the badge and a number.
    expect(find.byKey(const ValueKey('task-updates-count-t1')), findsOneWidget);
  });

  testWidgets('Chaim 11-24: replies sit under their update, a long one reads '
      'more, Like counts, and Files lists the thread files', (tester) async {
    Map<String, dynamic> u(String id, String body, {String? parent}) => {
      'id': id,
      'parent_id': parent,
      'body': body,
      'author': {'id': 'u-2', 'name': 'Shoval Ohayon'},
      'created_at': '2026-11-20T10:00:00Z',
      'likes': 0,
      'liked': false,
      'seen': 3,
      'attachments': id == 'u1'
          ? [
              {
                'id': 'a1',
                'name': 'quote.pdf',
                'mime': 'application/pdf',
                'size': 10,
                'url': 'https://x.test/a1',
              },
            ]
          : const [],
    };
    thread = [
      u('u1', List.filled(9, 'A long line of the update').join('\n')),
      u('r1', 'Thanks', parent: 'u1'),
    ];
    addTearDown(() => thread = const []);
    await pump(tester);

    expect(find.byKey(const ValueKey('task-update-more-u1')), findsOneWidget);
    expect(find.text('Read more'), findsOneWidget);
    expect(find.byKey(const ValueKey('task-update-seen-u1')), findsOneWidget);
    // The reply is drawn after its update, indented.
    final top = tester.getTopLeft(
      find.byKey(const ValueKey('task-update-body-u1')),
    );
    final reply = tester.getTopLeft(
      find.byKey(const ValueKey('task-update-body-r1')),
    );
    expect(reply.dy, greaterThan(top.dy));
    expect(reply.dx, greaterThan(top.dx));
    expect(
      find.byKey(const ValueKey('task-update-reply-r1')),
      findsNothing,
      reason: 'one level of replies',
    );

    await tester.ensureVisible(
      find.byKey(const ValueKey('task-update-like-u1')),
    );
    await tester.tap(find.byKey(const ValueKey('task-update-like-u1')));
    await tester.pumpAndSettle();
    expect(find.text('Like · 1'), findsOneWidget);

    await tester.ensureVisible(find.byKey(const ValueKey('task-thread-files')));
    await tester.tap(find.byKey(const ValueKey('task-thread-files')));
    await tester.pumpAndSettle();
    expect(find.text('Files · 1'), findsOneWidget);
    expect(find.textContaining('quote.pdf'), findsWidgets);
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('row 78 (Brian 11-30): newest update first under the '
      'composer, replies oldest first', (tester) async {
    Map<String, dynamic> u(String id, String at, {String? parent}) => {
      'id': id,
      'parent_id': parent,
      'body': 'Body $id',
      'author': {'id': 'u-2', 'name': 'Shoval Ohayon'},
      'created_at': at,
      'likes': 0,
      'liked': false,
      'seen': 0,
      'attachments': const [],
    };
    // Server order on purpose mixed.
    thread = [
      u('r2', '2026-11-20T11:54:00Z', parent: 'old'),
      u('old', '2026-11-20T09:00:00Z'),
      u('new', '2026-11-20T12:00:00Z'),
      u('r1', '2026-11-20T11:46:00Z', parent: 'old'),
    ];
    addTearDown(() => thread = const []);
    await pump(tester);
    double y(String id) =>
        tester.getTopLeft(find.byKey(ValueKey('task-update-body-$id'))).dy;
    final composer = tester
        .getTopLeft(find.byKey(const Key('task-update-body')))
        .dy;
    expect(composer, lessThan(y('new')), reason: 'composer on top');
    expect(y('new'), lessThan(y('old')), reason: 'newest first');
    expect(y('old'), lessThan(y('r1')));
    expect(y('r1'), lessThan(y('r2')), reason: 'replies oldest first');
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('row 70: on a phone updates are chat bubbles; wide, plain', (
    tester,
  ) async {
    thread = [
      {
        'id': 'u1',
        'parent_id': null,
        'body': 'On my way',
        'author': {'id': 'u-2', 'name': 'Shoval Ohayon'},
        'created_at': '2026-11-20T10:00:00Z',
        'likes': 0,
        'seen': 0,
        'attachments': const [],
      },
    ];
    addTearDown(() => thread = const []);
    await pump(tester, width: 390);
    expect(find.byKey(const ValueKey('task-update-bubble-u1')), findsOneWidget);
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('row 70: a wide panel keeps the plain update card', (
    tester,
  ) async {
    thread = [
      {
        'id': 'u1',
        'parent_id': null,
        'body': 'On my way',
        'author': {'id': 'u-2', 'name': 'Shoval Ohayon'},
        'created_at': '2026-11-20T10:00:00Z',
        'likes': 0,
        'seen': 0,
        'attachments': const [],
      },
    ];
    addTearDown(() => thread = const []);
    await pump(tester);
    expect(find.byKey(const ValueKey('task-update-body-u1')), findsOneWidget);
    expect(find.byKey(const ValueKey('task-update-bubble-u1')), findsNothing);
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('Chaim 11-24: checklist lines tick, the bell follows, bold '
      'shows, and the composer has its tools', (tester) async {
    thread = [
      {
        'id': 'u1',
        'parent_id': null,
        'body': 'Steps **now**\n☐ Order the liner',
        'author': {'id': 'u-2', 'name': 'Shoval Ohayon'},
        'created_at': '2026-11-20T10:00:00Z',
        'likes': 0,
        'seen': 0,
        'attachments': const [],
      },
    ];
    addTearDown(() => thread = const []);
    await pump(tester);

    final box = find.byKey(const ValueKey('task-update-check-u1-1'));
    expect(tester.widget<CheckboxListTile>(box).value, isFalse);
    await tester.ensureVisible(box);
    await tester.tap(box);
    await tester.pumpAndSettle();
    expect(log.last.$2, '/tasks/t1/updates/u1/check');
    expect(tester.widget<CheckboxListTile>(box).value, isTrue);

    await tester.ensureVisible(
      find.byKey(const ValueKey('task-update-follow-u1')),
    );
    await tester.tap(find.byKey(const ValueKey('task-update-follow-u1')));
    await tester.pumpAndSettle();
    expect(find.byIcon(Icons.notifications_active), findsOneWidget);

    await tester.ensureVisible(
      find.byKey(const Key('task-update-tool-checklist')),
    );
    await tester.tap(find.byKey(const Key('task-update-tool-checklist')));
    await tester.pump();
    expect(
      tester
          .widget<TextField>(find.byKey(const Key('task-update-body')))
          .controller!
          .text,
      '☐ ',
    );

    // Jose 11-25: Bold, Italic, Underline as on Monday; saved as <b>.
    final field = find.byKey(const Key('task-update-body'));
    await tester.enterText(field, '');
    await tester.tap(find.byKey(const Key('task-update-tool-bold')));
    await tester.pump();
    await tester.enterText(field, 'Call now');
    await tester.pump();
    final composer =
        tester.widget<TextField>(field).controller! as FormattedNotesController;
    expect(composer.markup, '<b>Call now</b>');
    await tester.pump(const Duration(seconds: 3));
  });

  testWidgets('Ranya 12-02: a search hides a group with nothing matching, '
      'says No tasks match, and clearing it brings the group back', (
    tester,
  ) async {
    await pump(tester);
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    expect(find.text('1 task'), findsOneWidget);

    await tester.enterText(
      find.descendant(
        of: find.byKey(const Key('tasks-search')),
        matching: find.byType(TextField),
      ),
      'nothing like this',
    );
    await tester.pumpAndSettle();
    expect(find.text('1 task'), findsNothing);
    expect(find.text('0 tasks'), findsNothing);
    expect(find.byKey(const Key('tasks-no-match')), findsOneWidget);

    await tester.enterText(
      find.descendant(
        of: find.byKey(const Key('tasks-search')),
        matching: find.byType(TextField),
      ),
      '',
    );
    await tester.pumpAndSettle();
    expect(find.text('1 task'), findsOneWidget);
    expect(find.byKey(const Key('tasks-no-match')), findsNothing);
  });

  testWidgets('Remind me: the pending reminder is listed, a new one posts '
      'its time, and one is removed (Shoval 11-20)', (tester) async {
    await pump(tester);
    expect(find.textContaining('Call the supplier'), findsOneWidget);
    expect(find.textContaining('Rung already'), findsNothing);

    final remind = find.byKey(const ValueKey('task-remind-me'));
    await tester.ensureVisible(remind);
    await tester.tap(remind);
    await tester.pumpAndSettle();
    await tester.enterText(
      find.descendant(
        of: find.byKey(const ValueKey('task-remind-when')),
        matching: find.byType(TextField),
      ),
      '2099-01-06 09:30',
    );
    final save = find.byKey(const ValueKey('task-remind-save'));
    await tester.ensureVisible(save);
    await tester.tap(save);
    await tester.pumpAndSettle();
    final posted = log.lastWhere(
      (e) => e.$1 == 'POST' && e.$2 == '/tasks/t1/reminders',
    );
    expect((posted.$3 as Map)['remind_at'], startsWith('2099-01-0'));

    final remove = find.byKey(const ValueKey('task-reminder-remove-r1'));
    await tester.ensureVisible(remove);
    await tester.tap(remove);
    await tester.pumpAndSettle();
    expect(
      log.any((e) => e.$1 == 'DELETE' && e.$2 == '/tasks/t1/reminders/r1'),
      isTrue,
    );
  });

  testWidgets('Briana 12-02: a half-written update is still there when the '
      'panel is rebuilt (minimised, closed and reopened)', (tester) async {
    await pump(tester);
    await tester.enterText(
      find.byKey(const Key('task-update-body')),
      'Half a thought',
    );
    await tester.pump();
    await tester.tap(find.byTooltip('Close Lakeview'));
    await settle(tester);
    expect(find.byKey(const Key('task-update-body')), findsNothing);

    final open = find.byKey(const ValueKey('task-open-t1'));
    await tester.ensureVisible(open);
    await tester.pumpAndSettle();
    await tester.tap(open);
    await tester.pumpAndSettle();
    expect(
      tester
          .widget<TextField>(find.byKey(const Key('task-update-body')))
          .controller!
          .text,
      'Half a thought',
    );
  });

  testWidgets('Ranya 12-03: a bell opening an update, with the task already '
      'docked, lands on that update and nothing throws', (tester) async {
    Map<String, dynamic> u(String id, String body, {String? parent}) => {
      'id': id,
      'parent_id': parent,
      'body': body,
      'author': {'id': 'u-2', 'name': 'Natalie Escobar'},
      'created_at': '2026-12-03T13:20:00Z',
      'likes': 0,
      'liked': false,
      'seen': 1,
      'attachments': const [],
    };
    thread = [
      u('u1', 'cx called upset'),
      u('u2', 'checking call for confirmation'),
    ];
    addTearDown(() => thread = const []);
    await pump(tester); // t1 docked, as Ranya had the board open
    for (final id in ['t1', 't9', 't9', 't1']) {
      DeepLinks.open(
        DeepLink(module: 'tasks', type: 'task', id: id, update: 'u2'),
      );
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      expect(find.byKey(const ValueKey('task-update-body-u2')), findsWidgets);
    }
  });
}
