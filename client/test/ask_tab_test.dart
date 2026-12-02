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
}
