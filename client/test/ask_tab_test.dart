import 'dart:async';
import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/ez_ai_here.dart';
import 'package:ezbizi_client/core/files.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/core/timestamps.dart';
import 'package:ezbizi_client/screens/ai_assistance/ask_tab.dart';
import 'package:flutter/gestures.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:ezbizi_client/core/mic_dictation.dart';
import 'package:ezbizi_client/core/session.dart';

/// AI Assistance › EzAI (design 220 A): ask, get an answer that points
/// at a screen; a change goes to the EzBizi team, who reply in the thread.
void main() {
  const answer = {
    'id': 'm-2',
    'role': 'assistant',
    'body': 'Not today. A line can be added by hand in Invoices.',
    'cites': [
      {'label': 'Financials › Invoices', 'path': '/financials/invoices'},
    ],
    'media': ['https://example.com/how-to-add-a-line.mp4'],
    'files': <Object>[],
    'created_at': '2026-12-01T15:00:00Z',
  };
  Map<String, Object?> thread({String? status}) => {
    'id': 't-1',
    'title': 'Tip field on invoices',
    'status': status,
    'release_version': status == 'merged' ? '0.0.0693' : null,
    'messages': [
      {
        'id': 'm-1',
        'role': 'user',
        'body': 'Can the invoice have a tip line?',
        'cites': <Object>[],
        'files': [
          {'index': 0, 'name': 'invoice.png', 'mime': 'image/png', 'size': 9},
        ],
        'created_at': '2026-12-01T15:00:00Z',
      },
      answer,
      if (status != null)
        {
          'id': 'm-3',
          'role': 'team',
          'body': 'Added a tip line; it ships next.',
          'cites': <Object>[],
          'files': <Object>[],
          'created_at': '2026-12-01T16:00:00Z',
        },
    ],
  };

  late List<http.BaseRequest> sent;
  late List<String> bodies;

  Future<void> pump(
    WidgetTester tester,
    Future<http.Response> Function(http.Request r) handler, {
    Size size = const Size(1400, 900),
    Future<PickedBytes?> Function({String accept})? pick,
    MicDictation? mic,
  }) async {
    tester.view.physicalSize = size;
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    sent = [];
    bodies = [];
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: AskTab(
            api: ApiClient(
              client: MockClient((r) {
                sent.add(r);
                bodies.add(latin1.decode(r.bodyBytes));
                return handler(r);
              }),
            ),
            formats: DisplayFormats.fallback,
            pickFile: pick ?? ({String accept = ''}) async => null,
            clipboardImage: () async => null,
            mic: mic,
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  http.Response json(Object body, [int status = 200]) => http.Response(
    jsonEncode(body),
    status,
    headers: const {'content-type': 'application/json'},
  );

  testWidgets('asks a question with a picture; EzBizi is shown thinking, then '
      'answers with the screen it is about', (tester) async {
    final answered = Completer<http.Response>();
    await pump(
      tester,
      (r) {
        if (r.method == 'POST') return answered.future;
        return Future.value(json({'data': const []}));
      },
      pick: ({String accept = ''}) async =>
          const PickedBytes('invoice.png', [1, 2, 3]),
    );

    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-attach')));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('ask-composer')),
      'Can the invoice have a tip line?',
    );
    await tester.tap(find.byKey(const ValueKey('ask-send')));
    await tester.pump();

    expect(find.byKey(const ValueKey('ask-typing')), findsOneWidget);
    final post = sent.last;
    expect(post.url.path, endsWith('/ask/threads'));
    expect(post.headers['content-type'], startsWith('multipart/form-data'));
    expect(
      bodies.last,
      contains('name="body"\r\n\r\nCan the invoice have a tip line?'),
    );
    expect(bodies.last, contains('name="files[]"; filename="invoice.png"'));

    answered.complete(json({'data': thread()}, 201));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-typing')), findsNothing);
    expect(find.text(answer['body']! as String), findsOneWidget);
    expect(find.text('About: Financials › Invoices'), findsOneWidget);
    expect(find.text('Watch the video'), findsOneWidget);
    expect(find.text('Tip field on invoices'), findsWidgets);
  });

  testWidgets('a 503 says so in place and keeps the words to send again', (
    tester,
  ) async {
    await pump(tester, (r) async {
      if (r.method == 'POST') return json({'message': 'down'}, 503);
      return json({'data': const []});
    });
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('ask-composer')), 'Hi?');
    await tester.tap(find.byKey(const ValueKey('ask-send')));
    await tester.pumpAndSettle();
    expect(
      find.text('EzBizi could not answer just now. Send it again in a minute.'),
      findsOneWidget,
    );
    expect(find.text('Hi?'), findsOneWidget);
  });

  testWidgets('EzAI answers from its own worker: the reply lands on a later '
      'read of the thread, and a turn that never lands says so', (
    tester,
  ) async {
    var reads = 0;
    Map<String, Object?> t(bool answered) => {
      'id': 't-w',
      'title': 'Q',
      'mode': 'assistant',
      'messages': [
        {
          'id': 'u',
          'role': 'user',
          'body': 'How many jobs?',
          'cites': <Object>[],
          'files': <Object>[],
          'created_at': '2026-12-03T15:00:00Z',
        },
        if (answered)
          {
            'id': 'a',
            'role': 'assistant',
            'body': 'Six jobs.',
            'cites': <Object>[],
            'files': <Object>[],
            'created_at': '2026-12-03T15:00:05Z',
          },
      ],
    };
    var answerAt = 2;
    await pump(tester, (r) async {
      if (r.method == 'POST') return json({'data': t(false)}, 201);
      if (r.url.path.endsWith('/ask/threads/t-w')) {
        reads++;
        return json({'data': t(reads >= answerAt)});
      }
      return json({'data': const []});
    });
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('ask-composer')),
      'How many jobs?',
    );
    await tester.tap(find.byKey(const ValueKey('ask-send')));
    await tester.pump(const Duration(seconds: 2));
    expect(find.text('Six jobs.'), findsNothing);
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    expect(find.textContaining('Six jobs.'), findsOneWidget);

    // Never answered: after 150 s it says so, and stops waiting.
    answerAt = 1 << 30;
    await tester.enterText(
      find.byKey(const ValueKey('ask-composer')),
      'Again?',
    );
    await tester.tap(find.byKey(const ValueKey('ask-send')));
    for (var i = 0; i < 110; i++) {
      await tester.pump(const Duration(milliseconds: 1500));
    }
    await tester.pumpAndSettle();
    expect(
      find.text('EzAI could not finish that one. Send it again.'),
      findsOneWidget,
    );
  });

  testWidgets('the record open behind EzAI offers its actions and rides '
      'with the question', (tester) async {
    addTearDown(() => ezAiOnScreen(null));
    ezAiOnScreen('jobs');
    ezAiLookAt('job', 'j-1');
    await pump(tester, (r) async {
      if (r.method == 'POST') {
        return json({
          'data': {
            'id': 't-h',
            'title': 'Summarize this job',
            'mode': 'assistant',
            'messages': [
              {
                'id': 'u',
                'role': 'user',
                'body': 'Summarize this job',
                'cites': <Object>[],
                'files': <Object>[],
                'created_at': '2026-12-03T15:00:00Z',
              },
              {
                'id': 'a',
                'role': 'assistant',
                'body': 'Booked for Friday.',
                'cites': <Object>[],
                'files': <Object>[],
                'created_at': '2026-12-03T15:00:04Z',
              },
            ],
          },
        }, 201);
      }
      return json({'data': const []});
    });
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-here')), findsOneWidget);
    await tester.tap(find.text('Summarize this job'));
    await tester.pumpAndSettle();
    final post = bodies[sent.indexWhere((r) => r.method == 'POST')];
    expect(post, contains('jobs:job:j-1'));
    expect(find.textContaining('Booked for Friday.'), findsOneWidget);

    // Closed: no actions.
    ezAiLookAt('job', null);
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-here')), findsNothing);
  });

  testWidgets('a rich answer: its table, the records it names, where it '
      'read from, and next questions that ask', (tester) async {
    await pump(tester, (r) async {
      if (r.method == 'POST') {
        return json({
          'data': {'id': 't-r', 'mode': 'assistant', 'messages': []},
        });
      }
      if (r.url.path.endsWith('/ask/threads/t-r')) {
        return json({
          'data': {
            'id': 't-r',
            'title': 'Jobs',
            'mode': 'assistant',
            'messages': [
              {
                'id': 'u',
                'role': 'user',
                'body': 'Jobs this week?',
                'cites': <Object>[],
                'files': <Object>[],
                'created_at': '2026-12-03T15:00:00Z',
              },
              {
                'id': 'a',
                'role': 'assistant',
                'body': 'Two jobs.',
                'cites': <Object>[],
                'files': <Object>[],
                'steps': [
                  {'label': 'Reading Jobs · 2 found', 'done': true, 'ms': 0},
                ],
                'table': {
                  'columns': ['Job', 'Day'],
                  'rows': [
                    ['Chimney sweep', 'Mon'],
                    ['Water heater', 'Fri'],
                  ],
                },
                'records': [
                  {'type': 'job', 'id': 'j-1', 'label': 'Chimney sweep'},
                ],
                'follow_ups': ['Which are unpaid?'],
                'created_at': '2026-12-03T15:00:04Z',
              },
            ],
          },
        });
      }
      return json({
        'data': [
          {'id': 't-r', 'title': 'Jobs', 'mode': 'assistant'},
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-r')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-table-a')), findsOneWidget);
    expect(find.text('Water heater'), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-record-j-1')), findsOneWidget);
    expect(find.text('Read from: Jobs · 2 found'), findsOneWidget);
    await tester.tap(
      find.byKey(const ValueKey('ask-follow-Which are unpaid?')),
    );
    await tester.pumpAndSettle();
    final post = bodies[sent.indexWhere((r) => r.method == 'POST')];
    expect(post, contains('Which are unpaid?'));
  });

  testWidgets('a change, without Build, is filed as a suggestion with one '
      'tap (Shneor 12-04)', (tester) async {
    var filed = false;
    Map<String, Object?> t() => {
      'id': 't-c',
      'title': 'Cost column',
      'mode': 'assistant',
      'messages': [
        {
          'id': 'u',
          'role': 'user',
          'body': 'Add a second cost column',
          'cites': <Object>[],
          'files': <Object>[],
          'created_at': '2026-12-04T10:00:00Z',
        },
        {
          'id': 'a',
          'role': 'assistant',
          'body':
              'That is a change to EzBizi itself. Tap Send as a suggestion and it goes to the EzBizi team with your words.',
          'cites': <Object>[],
          'files': <Object>[],
          'offer_suggestion': !filed,
          'created_at': '2026-12-04T10:00:03Z',
        },
        if (filed)
          {
            'id': 's',
            'role': 'assistant',
            'body':
                'Sent as a suggestion. You will see its status in your list.',
            'cites': <Object>[],
            'files': <Object>[],
            'created_at': '2026-12-04T10:00:09Z',
          },
      ],
    };
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/to-suggestion/a')) {
        filed = true;
        return json({'data': t()}, 201);
      }
      if (r.url.path.endsWith('/ask/threads/t-c')) return json({'data': t()});
      return json({
        'data': [
          {'id': 't-c', 'title': 'Cost column', 'mode': 'assistant'},
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-c')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-to-suggestion-a')));
    await tester.pumpAndSettle();
    expect(find.textContaining('Sent as a suggestion.'), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-to-suggestion-a')), findsNothing);
  });

  testWidgets('sidebar A (Jose 12-04): a section, moving into it, the '
      'filter icon, unread dots and search over the words', (tester) async {
    String? section;
    await pump(tester, (r) async {
      if (r.method == 'PATCH' && r.url.path.endsWith('/ask/threads/t-1')) {
        section = (jsonDecode(r.body) as Map)['section'] as String?;
        return json({'data': thread()});
      }
      if (r.method == 'PATCH') return json({'data': <String, Object>{}});
      if (r.url.queryParameters['q'] == 'Montano') {
        return json({
          'data': [
            {'id': 't-3', 'title': 'Dispatchers'},
          ],
        });
      }
      return json({
        'data': [
          {
            'id': 't-1',
            'title': 'Tip field',
            'mode': 'assistant',
            'section': section,
            'unread': true,
          },
          {
            'id': 't-2',
            'title': 'Dark mode',
            'mode': 'build',
            'status': 'live',
          },
          {'id': 't-3', 'title': 'Dispatchers', 'mode': 'assistant'},
          {'id': 't-4', 'title': 'Hey there', 'mode': 'assistant'},
        ],
      });
    });
    expect(find.byKey(const ValueKey('ask-row-unread')), findsOneWidget);

    // A section, named in the list, no dialog.
    await tester.tap(find.byKey(const ValueKey('ask-add-section')));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('ask-new-section')),
      'Hiring',
    );
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await tester.pumpAndSettle();
    expect(
      bodies.where((b) => b.contains('ezai.sections') && b.contains('Hiring')),
      hasLength(1),
    );
    expect(find.textContaining('Hiring'), findsOneWidget);

    // Move a conversation into it.
    await tester.tap(
      find.byKey(const ValueKey('ask-thread-t-1')),
      buttons: kSecondaryButton,
    );
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-menu-section')));
    await tester.pumpAndSettle();
    await tester.tap(find.textContaining('Hiring').last);
    await tester.pumpAndSettle();
    expect(section, startsWith('hiring-'));

    // The filter: one icon, one small chip.
    await tester.tap(find.byKey(const ValueKey('ask-filter')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-filter-assistant')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-thread-t-2')), findsNothing);
    expect(find.byKey(const ValueKey('ask-thread-t-3')), findsOneWidget);
    await tester.tap(
      find.descendant(
        of: find.byKey(const ValueKey('ask-filter-chip')),
        matching: find.byType(Icon),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-thread-t-2')), findsOneWidget);

    // Search finds the words, not only titles.
    await tester.enterText(find.byType(TextField).first, 'Montano');
    await tester.pump(const Duration(milliseconds: 400));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-thread-t-3')), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-thread-t-4')), findsNothing);
  });

  testWidgets('sidebar A phase 3: branches nest under their parent; Branch, '
      'Branch from here, Move down and Alt+P', (tester) async {
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/branch')) {
        return json({
          'data': {
            'id': 't-9',
            'title': 'Branch: Tip field',
            'mode': 'assistant',
            'messages': <Object>[],
          },
        }, 201);
      }
      if (r.url.path.endsWith('/order')) return http.Response('', 204);
      if (r.method == 'PATCH') return json({'data': thread()});
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({'data': thread()});
      }
      if (r.url.path.contains('/ask/threads/t-')) {
        return json({
          'data': {
            'id': 't-9',
            'title': 'Branch',
            'mode': 'assistant',
            'messages': <Object>[],
          },
        });
      }
      return json({
        'data': [
          {'id': 't-1', 'title': 'Tip field', 'mode': 'assistant'},
          {
            'id': 't-2',
            'title': 'Only remote ones',
            'mode': 'assistant',
            'parent_id': 't-1',
          },
          {'id': 't-3', 'title': 'Dispatchers', 'mode': 'assistant'},
        ],
      });
    });
    expect(find.byKey(const ValueKey('ask-nested-t-2')), findsOneWidget);

    // Move down: the group's new order goes to the server.
    await tester.tap(
      find.byKey(const ValueKey('ask-thread-t-1')),
      buttons: kSecondaryButton,
    );
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-menu-down')));
    await tester.pumpAndSettle();
    final order =
        bodies[sent.lastIndexWhere((r) => r.url.path.endsWith('/order'))];
    expect(order, contains('"ids":["t-3","t-1"]'));

    // Branch from here, under an answer.
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-branch-m-2')));
    await tester.pumpAndSettle();
    final branch =
        bodies[sent.lastIndexWhere((r) => r.url.path.endsWith('/branch'))];
    expect(branch, contains('"message":"m-2"'));

    // Alt+P pins the open conversation.
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-3')));
    await tester.pumpAndSettle();
    await tester.showKeyboard(find.byKey(const ValueKey('ask-composer')));
    await tester.sendKeyDownEvent(LogicalKeyboardKey.altLeft);
    await tester.sendKeyEvent(LogicalKeyboardKey.keyP);
    await tester.sendKeyUpEvent(LogicalKeyboardKey.altLeft);
    await tester.pumpAndSettle();
    expect(
      sent.where((r) => r.method == 'PATCH' && r.url.path.endsWith('/t-3')),
      hasLength(1),
    );
  });

  testWidgets('every conversation has details: about, who sees it, its '
      'branches and attachments (sidebar A phase 4)', (tester) async {
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({'data': thread()});
      }
      return json({
        'data': [
          {'id': 't-1', 'title': 'Tip field', 'mode': 'assistant'},
          {
            'id': 't-2',
            'title': 'Only tips',
            'mode': 'assistant',
            'parent_id': 't-1',
          },
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    final panel = find.byKey(const ValueKey('ask-panel'));
    expect(panel, findsOneWidget);
    expect(
      find.descendant(of: panel, matching: find.text('Only you')),
      findsOneWidget,
    );
    expect(
      find.descendant(
        of: panel,
        matching: find.byKey(const ValueKey('ask-detail-link-t-2')),
      ),
      findsOneWidget,
    );
    expect(
      find.descendant(
        of: panel,
        matching: find.byKey(const ValueKey('ask-attachment-m-1-0')),
      ),
      findsOneWidget,
    );
    expect(
      find.descendant(of: panel, matching: find.textContaining('Outputs')),
      findsNothing,
    );
  });

  testWidgets('Stop while EzAI works, then Try again', (tester) async {
    var state = 'waiting';
    Map<String, Object?> msg(
      String id,
      String role,
      String body, {
      bool failed = false,
    }) => {
      'id': id,
      'role': role,
      'body': body,
      'cites': <Object>[],
      'files': <Object>[],
      'failed': failed,
      'created_at': '2026-12-03T15:00:00Z',
    };
    Map<String, Object?> t() => {
      'id': 't-s',
      'title': 'Q',
      'mode': 'assistant',
      'messages': [
        msg('u', 'user', 'How many jobs?'),
        if (state == 'stopped')
          msg('x', 'assistant', 'Stopped. Nothing was changed.', failed: true),
        if (state == 'answered') msg('a', 'assistant', 'Six jobs.'),
      ],
    };
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/cancel')) {
        state = 'stopped';
        return json({'data': t()});
      }
      if (r.url.path.endsWith('/retry')) {
        state = 'retrying';
        return json({'data': t()});
      }
      if (r.method == 'POST') return json({'data': t()}, 201);
      if (r.url.path.endsWith('/ask/threads/t-s')) {
        if (state == 'retrying') state = 'answered';
        return json({'data': t()});
      }
      return json({'data': const []});
    });
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('ask-composer')),
      'How many jobs?',
    );
    await tester.tap(find.byKey(const ValueKey('ask-send')));
    await tester.pump(const Duration(seconds: 2));
    await tester.tap(find.byKey(const ValueKey('ask-stop')));
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    expect(
      find.textContaining('Stopped. Nothing was changed.'),
      findsOneWidget,
    );
    expect(find.byKey(const ValueKey('ask-stop')), findsNothing);

    await tester.tap(find.byKey(const ValueKey('ask-retry')));
    await tester.pump(const Duration(seconds: 2));
    await tester.pumpAndSettle();
    expect(find.textContaining('Six jobs.'), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-retry')), findsNothing);
  });

  testWidgets('the EzBizi team replies in the thread with its status; '
      'there is no suggestion button', (tester) async {
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({'data': thread(status: 'merged')});
      }
      return json({
        'data': [
          {
            'id': 't-1',
            'title': 'Tip field on invoices',
            'updated_at': '2026-12-01T15:00:00Z',
            'status': 'merged',
            'release_version': '0.0.0693',
          },
        ],
      });
    });
    expect(find.textContaining('Merged in 0.0.0693'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    expect(find.text('EzBizi team'), findsOneWidget);
    expect(find.text('Added a tip line; it ships next.'), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-stage')), findsOneWidget);
    expect(find.text('Make this a suggestion'), findsNothing);
    expect(find.byKey(const ValueKey('ask-delete')), findsNothing);
  });

  testWidgets('a phone shows the list, then one conversation with its '
      'status, and back', (tester) async {
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({'data': thread(status: 'building')});
      }
      return json({
        'data': [
          {
            'id': 't-1',
            'title': 'Tip field on invoices',
            'updated_at': '2026-12-01T15:00:00Z',
            'status': 'building',
          },
        ],
      });
    }, size: const Size(390, 844));

    expect(find.byKey(const ValueKey('ask-chat')), findsNothing);
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-threads')), findsNothing);
    expect(find.byKey(const ValueKey('ask-stage')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('ask-back')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-threads')), findsOneWidget);
  });

  // Bar, 01a23c43 (12-03): on an iPhone Duo's cover the conversation keeps
  // about 200 under the module's header, and an attachment pushed the box
  // off the bottom ("bottom overflowed by 50 pixels"). The composer keeps
  // its box in view.
  // Jose 12-03: "all of it, except the example prompts". A new
  // conversation is the mascot and one line, with nothing to tap but the box.
  testWidgets('a new conversation is calm: one line, no example prompts', (
    tester,
  ) async {
    await pump(tester, (r) async => json({'data': const []}));
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-welcome')), findsOneWidget);
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('ask-welcome')),
        matching: find.byType(ActionChip),
      ),
      findsNothing,
    );
  });

  testWidgets('a short screen keeps the box in view after attaching', (
    tester,
  ) async {
    await pump(
      tester,
      (r) async => json({'data': const []}),
      size: const Size(375, 200),
      pick: ({String accept = ''}) async =>
          const PickedBytes('photo-from-the-library.jpg', [1, 2, 3]),
    );
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    for (var i = 0; i < 2; i++) {
      await tester.tap(find.byKey(const ValueKey('ask-attach')));
      await tester.pumpAndSettle();
    }
    expect(tester.takeException(), isNull);
    expect(find.byKey(const ValueKey('ask-composer')).hitTestable(), findsOne);
    expect(find.byKey(const ValueKey('ask-send')).hitTestable(), findsOne);
  });

  testWidgets('right-click opens the conversation menu: pin, archive, and a '
      'delete that asks first; Build rows carry the hammer', (tester) async {
    var pinned = false;
    var archived = false;
    await pump(tester, (r) async {
      if (r.method == 'PATCH') {
        final b = jsonDecode(r.body) as Map;
        pinned = b['pinned'] ?? pinned;
        archived = b['archived'] ?? archived;
        return json({'data': thread()});
      }
      if (r.method == 'DELETE') return json({'data': null});
      return json({
        'data': [
          {
            'id': 't-1',
            'title': 'Tip field',
            'status': null,
            'pinned': pinned,
            'archived': archived,
          },
          {
            'id': 't-2',
            'title': 'Dark mode',
            'mode': 'build',
            'status': 'live',
          },
        ],
      });
    });
    expect(find.byKey(const ValueKey('ask-row-mode-build')), findsOneWidget);
    expect(
      find.byKey(const ValueKey('ask-row-mode-assistant')),
      findsOneWidget,
    );

    Future<void> menu(String item) async {
      await tester.tap(
        find.byKey(const ValueKey('ask-thread-t-1')),
        buttons: kSecondaryButton,
      );
      await tester.pumpAndSettle();
      await tester.tap(find.text(item));
      await tester.pumpAndSettle();
    }

    await menu('Pin');
    expect(bodies.where((b) => b.contains('"pinned":true')), hasLength(1));
    expect(find.byKey(const ValueKey('ask-row-pinned')), findsOneWidget);

    await menu('Archive');
    expect(bodies.where((b) => b.contains('"archived":true')), hasLength(1));
    expect(find.byKey(const ValueKey('ask-archived')), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-thread-t-1')), findsNothing);
    await tester.tap(find.byKey(const ValueKey('ask-archived')));
    await tester.pumpAndSettle();

    await menu('Delete');
    expect(sent.where((r) => r.method == 'DELETE'), isEmpty);
    await tester.tap(find.byKey(const ValueKey('ask-menu-delete-confirm')));
    await tester.pumpAndSettle();
    expect(
      sent.where((r) => r.method == 'DELETE').single.url.path,
      endsWith('/ask/threads/t-1'),
    );
  });

  testWidgets('deleting asks in place first', (tester) async {
    await pump(tester, (r) async {
      if (r.method == 'DELETE') return json({'data': null});
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({'data': thread()});
      }
      return json({
        'data': [
          {'id': 't-1', 'title': 'Tip field on invoices', 'status': null},
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    // Delete lives in the conversation's ⋯ menu (Jose 12-04).
    await tester.tap(find.byKey(const ValueKey('ask-more')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-delete')));
    await tester.pumpAndSettle();
    expect(sent.where((r) => r.method == 'DELETE'), isEmpty);
    await tester.tap(find.byKey(const ValueKey('ask-delete-confirm')));
    await tester.pumpAndSettle();
    expect(sent.last.method, 'GET');
    expect(
      sent.where((r) => r.method == 'DELETE').single.url.path,
      endsWith('/ask/threads/t-1'),
    );
  });

  testWidgets('the mic dictates into the box to edit, shows it is '
      'listening, and cancel sends nothing', (tester) async {
    final mic = _FakeMic();
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/ask/threads/dictate')) {
        return json({
          'data': {'text': 'Make Booking look like Workiz.'},
        });
      }
      return json({'data': const []});
    }, mic: mic);
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('ask-composer')), 'Hi.');

    await tester.tap(find.byKey(const ValueKey('ask-mic')));
    await tester.pump();
    expect(find.byKey(const ValueKey('ask-listening')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('ask-mic-cancel')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-listening')), findsNothing);
    expect(sent.where((r) => r.url.path.endsWith('/dictate')), isEmpty);

    await tester.tap(find.byKey(const ValueKey('ask-mic')));
    await tester.pump();
    await tester.tap(find.byKey(const ValueKey('ask-mic')));
    await tester.pumpAndSettle();
    expect(sent.last.url.path, endsWith('/ask/threads/dictate'));
    expect(bodies.last, contains('filename="dictation.m4a"'));
    // In the box, not sent: the person reads it first.
    expect(find.text('Hi. Make Booking look like Workiz.'), findsOneWidget);
    expect(
      sent.where(
        (r) => r.method == 'POST' && r.url.path.endsWith('/ask/threads'),
      ),
      isEmpty,
    );
  });

  testWidgets('an action waits for Confirm, a delete asks twice, and a '
      'screen it opened can be opened again', (tester) async {
    Map<String, Object?> withAction(String state) => {
      'id': 't-1',
      'title': 'Delete Ann',
      'status': null,
      'messages': [
        {
          'id': 'a-1',
          'role': 'assistant',
          'body':
              'Delete the customer Ann Lee. Tap Confirm to do it, or Cancel.',
          'cites': <Object>[],
          'files': <Object>[],
          'action': {
            'method': 'DELETE',
            'path': 'customers/c-1',
            'summary': 'Delete the customer Ann Lee.',
            'rows': 1,
            'twice': true,
            'state': state,
          },
          'open': {'path': '/reports?tab=jobs', 'label': 'Reports › Jobs'},
          'created_at': '2026-12-02T15:00:00Z',
        },
      ],
    };
    var asked = 0;
    await pump(tester, (r) async {
      final p = r.url.path;
      if (p.endsWith('/actions/a-1')) {
        asked++;
        final body = jsonDecode(r.body) as Map;
        if (body['again'] != true) {
          return json({'message': 'Confirm once more.', 'again': true}, 409);
        }
        return json({'data': withAction('done')});
      }
      if (p.endsWith('/ask/threads/t-1')) {
        return json({'data': withAction('pending')});
      }
      return json({
        'data': [
          {'id': 't-1', 'title': 'Delete Ann', 'status': null},
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    expect(find.text('Open Reports › Jobs'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('ask-confirm-a-1')));
    await tester.pumpAndSettle();
    expect(asked, 1);
    expect(find.text('Yes, do it'), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('ask-confirm-a-1')));
    await tester.pumpAndSettle();
    expect(asked, 2);
    expect(jsonDecode(bodies.last), {'decision': 'confirm', 'again': true});
    expect(find.text('Done'), findsOneWidget);
    expect(find.byKey(const ValueKey('ask-confirm-a-1')), findsNothing);
  });

  testWidgets('Build holders pick the mode; a change request offers Send '
      'to Build; the screen\'s company rides with the message', (tester) async {
    tester.view.physicalSize = const Size(1400, 900);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final posts = <String, String>{};
    final api = ApiClient(
      client: MockClient((r) async {
        final p = r.url.path;
        if (p.endsWith('/me')) {
          return json({
            'data': {
              'id': 'u-1',
              'name': 'Eve',
              'email': 'eve@example.com',
              'has_avatar': false,
              'role': {'id': 'r', 'name': 'Lead Manager'},
              'permissions': ['ask_ezbizi.view', 'ask_ezbizi.build'],
              'modules': <Object>[],
              'preferences': <String, dynamic>{},
              'organization': {
                'id': 'org-1',
                'name': 'A1-Group',
                'franchise_label': 'Franchise',
                'is_read_only': false,
              },
              'scope': {
                'type': 'company',
                'id': 'co-9',
                'label': 'Everdoors',
                'path': ['A1-Group', 'Everdoors'],
              },
              'companies': <Object>[],
              'franchises': <Object>[],
            },
          });
        }
        if (r.method == 'POST') posts[p] = latin1.decode(r.bodyBytes);
        if (p.endsWith('/to-build/a-1')) {
          return json({
            'data': {
              'id': 't-2',
              'title': 'Purple button',
              'mode': 'build',
              'status': 'received',
              'messages': <Object>[],
            },
          }, 201);
        }
        if (p.endsWith('/ask/threads') && r.method == 'POST') {
          return json({
            'data': {
              'id': 't-1',
              'title': 'Purple button',
              'mode': 'assistant',
              'status': null,
              'messages': [
                {
                  'id': 'a-1',
                  'role': 'assistant',
                  'body': 'That is a change to EzBizi itself.',
                  'cites': <Object>[],
                  'files': <Object>[],
                  'offer_build': true,
                  'created_at': '2026-12-02T15:00:00Z',
                },
              ],
            },
          }, 201);
        }
        return json({'data': const []});
      }),
    );
    final session = Session(api);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: AskTab(
            api: api,
            formats: DisplayFormats.fallback,
            session: session,
            pickFile: ({String accept = ''}) async => null,
            clipboardImage: () async => null,
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-new')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-mode-toggle')), findsOneWidget);

    await tester.enterText(
      find.byKey(const ValueKey('ask-composer')),
      'Add a purple button',
    );
    await tester.tap(find.byKey(const ValueKey('ask-send')));
    await tester.pumpAndSettle();
    final sentNew = posts.entries
        .firstWhere((e) => e.key.endsWith('/ask/threads'))
        .value;
    expect(sentNew, contains('name="mode"\r\n\r\nassistant'));
    expect(sentNew, contains('name="view"\r\n\r\ncompany:co-9'));
    expect(find.text('Assistant'), findsWidgets);

    await tester.tap(find.byKey(const ValueKey('ask-to-build-a-1')));
    await tester.pumpAndSettle();
    expect(posts.keys.any((k) => k.endsWith('/to-build/a-1')), isTrue);
    // One pill says what it is and where it stands (Jose 12-04).
    expect(
      find.descendant(
        of: find.byKey(const ValueKey('ask-stage')),
        matching: find.text('Build · Received'),
      ),
      findsOneWidget,
    );
  });

  testWidgets('a picture shows in the bubble and opens full size; a '
      'conversation is renamed in place', (tester) async {
    // A 1x1 PNG.
    final png = base64Decode(
      'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
    );
    var title = 'Tip field on invoices';
    await pump(tester, (r) async {
      final p = r.url.path;
      if (p.contains('/files/m-1/0')) {
        return http.Response.bytes(
          png,
          200,
          headers: {'content-type': 'image/png'},
        );
      }
      if (r.method == 'PATCH') {
        title = (jsonDecode(r.body) as Map)['title'] as String;
        return json({
          'data': {...thread(), 'title': title},
        });
      }
      if (p.endsWith('/ask/threads/t-1')) return json({'data': thread()});
      return json({
        'data': [
          {'id': 't-1', 'title': title, 'status': null},
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-picture-m-1-0')), findsOneWidget);
    expect(find.widgetWithText(ActionChip, 'invoice.png'), findsNothing);
    await tester.ensureVisible(find.byKey(const ValueKey('ask-picture-m-1-0')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('ask-picture-m-1-0')));
    await tester.pumpAndSettle();
    expect(find.byType(InteractiveViewer), findsOneWidget);
    expect(find.byTooltip('Download'), findsOneWidget);
    await tester.pageBack();
    await tester.pumpAndSettle();

    await tester.tap(find.byKey(const ValueKey('ask-more')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Rename'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('ask-rename')), 'Tips');
    await tester.testTextInput.receiveAction(TextInputAction.done);
    await tester.pumpAndSettle();
    expect(jsonDecode(bodies.lastWhere((b) => b.contains('title'))), {
      'title': 'Tips',
    });
    expect(find.text('Tips'), findsWidgets);
  });

  testWidgets('a team reply with an HTML preview draws it in a frame, not '
      'as a file chip', (tester) async {
    await pump(tester, (r) async {
      if (r.url.path.contains('/files/t-9/0')) {
        return http.Response('<h1>Proposed</h1>', 200);
      }
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({
          'data': {
            'id': 't-1',
            'title': 'Booking tab',
            'mode': 'build',
            'status': 'building',
            'messages': [
              {
                'id': 't-9',
                'role': 'team',
                'body': 'Here is how it will look.',
                'cites': <Object>[],
                'files': [
                  {
                    'index': 0,
                    'name': 'booking-proposed.html',
                    'mime': 'text/html',
                    'size': 17,
                  },
                ],
                'created_at': '2026-12-02T15:00:00Z',
              },
            ],
          },
        });
      }
      return json({
        'data': [
          {
            'id': 't-1',
            'title': 'Booking tab',
            'mode': 'build',
            'status': 'building',
          },
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-preview-t-9-0')), findsOneWidget);
    expect(find.text('Preview: booking-proposed'), findsOneWidget);
    expect(find.text('DRAFT'), findsOneWidget);
    expect(
      find.widgetWithText(ActionChip, 'booking-proposed.html'),
      findsNothing,
    );
  });

  testWidgets('a Build request has a side panel: what it is about, the '
      "team's outputs, which open beside the chat; the list folds away", (
    tester,
  ) async {
    const png =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
    await pump(tester, (r) async {
      if (r.url.path.contains('/files/t-9/0')) {
        return http.Response.bytes(base64Decode(png), 200);
      }
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({
          'data': {
            'id': 't-1',
            'title': 'Booking tab',
            'mode': 'build',
            'status': 'merged',
            'release_version': '0.0.0701',
            'messages': [
              {
                'id': 'u-1',
                'role': 'user',
                'body': 'Booking tab like Workiz',
                'cites': <Object>[],
                'files': <Object>[],
                'created_at': '2026-12-02T14:00:00Z',
              },
              {
                'id': 't-9',
                'role': 'team',
                'body': 'Here it is.',
                'cites': <Object>[],
                'files': [
                  {
                    'index': 0,
                    'name': 'booking.png',
                    'mime': 'image/png',
                    'size': 68,
                  },
                  {
                    'index': 1,
                    'name': 'spec.pdf',
                    'mime': 'application/pdf',
                    'size': 9,
                  },
                ],
                'created_at': '2026-12-02T15:00:00Z',
              },
            ],
          },
        });
      }
      return json({
        'data': [
          {
            'id': 't-1',
            'title': 'Booking tab',
            'mode': 'build',
            'status': 'merged',
          },
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-panel')), findsOneWidget);
    // Its progress, with the release it rides on (Jose 12-04).
    expect(find.text('Merged · 0.0.0701'), findsOneWidget);
    expect(find.text('Live'), findsOneWidget);
    expect(find.text('Outputs (2)'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('ask-output-t-9-0')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-viewer')), findsOneWidget);
    expect(tester.getSize(find.byKey(const ValueKey('ask-viewer'))).width, 440);
    await tester.tap(find.byKey(const ValueKey('ask-viewer-back')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-panel')), findsOneWidget);

    // Bar 12-03: the list folds away and the conversation takes the room.
    expect(find.byKey(const ValueKey('ask-threads')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('ask-list-toggle')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('ask-threads')), findsNothing);
  });

  testWidgets('an answer carries its real steps, folded to one line that '
      'opens', (tester) async {
    await pump(tester, (r) async {
      if (r.url.path.endsWith('/ask/threads/t-1')) {
        return json({
          'data': {
            ...thread(),
            'messages': [
              {
                ...answer,
                'steps': [
                  {
                    'label': 'Understanding your message',
                    'done': true,
                    'ms': 900,
                  },
                  {'label': 'Reading Jobs · 170 found', 'done': true, 'ms': 0},
                ],
                'thought_ms': 1400,
              },
            ],
          },
        });
      }
      return json({
        'data': [
          {'id': 't-1', 'title': 'Tip field on invoices', 'status': null},
        ],
      });
    });
    await tester.tap(find.byKey(const ValueKey('ask-thread-t-1')));
    await tester.pumpAndSettle();
    expect(find.text('Thought for 1.4s · 2 steps'), findsOneWidget);
    expect(find.text('Reading Jobs · 170 found'), findsNothing);
    await tester.tap(find.byKey(const ValueKey('ez-ai-trace-summary')));
    await tester.pump();
    expect(find.text('Reading Jobs · 170 found'), findsOneWidget);
    expect(find.text('0.9s'), findsOneWidget);
  });
}

class _FakeMic extends MicDictation {
  @override
  Future<bool> start() async => true;

  @override
  Future<(String, List<int>)?> stop() async => ('dictation.m4a', [1, 2, 3]);

  @override
  Future<void> cancel() async {}
}
