import 'dart:async';
import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/files.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/core/timestamps.dart';
import 'package:ezbizi_client/screens/ai_assistance/ask_tab.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:ezbizi_client/core/mic_dictation.dart';

/// AI Assistance › Ez AI (design 220 A): ask, get an answer that points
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
}

class _FakeMic extends MicDictation {
  @override
  Future<bool> start() async => true;

  @override
  Future<(String, List<int>)?> stop() async => ('dictation.m4a', [1, 2, 3]);

  @override
  Future<void> cancel() async {}
}
