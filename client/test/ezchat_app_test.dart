import 'package:flutter_svg/flutter_svg.dart';
import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/os_notifications.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/core/token_store.dart';
import 'package:ezbizi_client/main_ezchat.dart';
import 'package:ezbizi_client/screens/phone/chat/chat_tab.dart';
import 'package:ezbizi_client/screens/login_screen.dart';
import 'package:ezbizi_client/widgets/error_note.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// EzChat, the chat companion app (Jose, 2026-11-25): sign in, then Chat.
void main() {
  setUp(() => EzBiziTheme.isEzChat = true);
  tearDown(() => EzBiziTheme.isEzChat = false);

  Future<void> pump(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final api = ApiClient(
      client: MockClient((r) async {
        final p = r.url.path;
        if (p.endsWith('/me')) {
          return _json({
            'data': {..._me, 'permissions': const <String>[]},
          });
        }
        if (p.endsWith('/auth/forgot')) {
          return _json({
            'message':
                'If that address has an account, a reset link is on its way.',
          });
        }
        if (p.endsWith('/chat/chats')) return _json({'data': <Object>[]});
        if (p.endsWith('/chat/contacts')) return _json({'data': <Object>[]});
        if (p.endsWith('/chat/pulse')) {
          return _json({
            'data': {'rev': 'r', 'typing': <String, Object>{}},
          });
        }
        if (p.endsWith('/chat/calls/ringing')) {
          return _json({'data': <Object>[]});
        }
        return _json({'message': 'no'}, 404);
      }),
    );
    await tester.pumpWidget(EzChatApp(api: api));
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 200)),
    );
    await tester.pump();
    addTearDown(() => tester.pumpWidget(const SizedBox()));
  }

  testWidgets('signed out: the EzChat sign-in, green, with no sign-up', (
    tester,
  ) async {
    await pump(tester);
    expect(find.byType(LoginScreen), findsOneWidget);
    final app = tester.widget<MaterialApp>(find.byType(MaterialApp));
    expect(app.title, 'EzChat');
    expect(app.theme!.colorScheme.primary, const Color(0xFF15803D));
  });

  // Jose 12-03: sign-in shows the same flat wordmark as the top bar.
  testWidgets('the EzChat wordmark, light on a light theme', (tester) async {
    await pump(tester);
    final mark = tester.widget<SvgPicture>(find.byKey(EzBiziTheme.wordmarkKey));
    expect(
      (mark.bytesLoader as SvgAssetLoader).assetName,
      'assets/logo/ezchat-wordmark-h-light.svg',
    );
  });

  // Design 213 B1: Chats · You along the bottom, out of the way in a chat.
  // Jose 12-02: Chats · Groups · Calls · You, Calls being history only (no
  // Call or Video buttons); the list runs under a
  // low floating bar; You edits the EzBizi profile.
  testWidgets('signed in: Chats, Groups, Calls and You along the bottom', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    // An iPhone's home indicator band.
    tester.view.padding = const FakeViewPadding(bottom: 34);
    tester.view.viewPadding = const FakeViewPadding(bottom: 34);
    addTearDown(tester.view.reset);
    Map<String, Object?> chat(String id, String type, String name) => {
      'id': id,
      'type': type,
      'name': name,
      'user_id': type == 'direct' ? 'u-$id' : null,
      'member_count': 3,
      'member_names': const <String>[],
      'online': false,
      'last': null,
      'unread': 0,
      'marked_unread': false,
      'pinned': false,
      'favorite': false,
      'archived': false,
      'muted': false,
    };
    final api = ApiClient(
      client: MockClient((r) async {
        final p = r.url.path;
        if (p.endsWith('/me')) {
          return _json({
            'data': {
              ..._me,
              'permissions': const ['phone.chat.view'],
            },
          });
        }
        if (p.endsWith('/me/profile')) {
          return _json({'first_name': 'Dana', 'last_name': 'Reyes'});
        }
        if (p.endsWith('/chat/pulse')) {
          return _json({
            'data': {'rev': 'r', 'typing': <String, Object>{}},
          });
        }
        if (p.endsWith('/chat/chats')) {
          return _json({
            'data': [
              chat('g-1', 'group', 'Dispatchers'),
              chat('c-1', 'direct', 'Ana Ruiz'),
            ],
          });
        }
        if (p.endsWith('/chat/calls')) {
          return _json({
            'data': [
              {
                'id': 'k1',
                'kind': 'call',
                'mine': false,
                'sent_at': '2026-11-25T14:02:00Z',
                'meta': {'status': 'missed', 'video': false},
                'chat': {'id': 'c-1', 'type': 'direct', 'name': 'Dispatch'},
              },
            ],
          });
        }
        if (p.endsWith('/me/deletion')) {
          return _json({
            'data': {'may_delete': true},
          });
        }
        return _json({'data': <Object>[]});
      }),
    );
    final session = Session(api);
    // adopt() keeps the token; the sign-in tests after this one need none.
    addTearDown(TokenStore.clear);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.ezChat(Brightness.light),
        home: EzChatHome(api: api, session: session),
      ),
    );
    await tester.runAsync(() => Future<void>.delayed(Duration.zero));
    await tester.pump();
    final bar = find.byKey(const ValueKey('ezchat-bar'));
    expect(bar, findsOneWidget);
    // Low, in the home indicator's band (34 - 14), as WhatsApp's.
    final pill = find.descendant(of: bar, matching: find.byType(Material));
    expect(tester.getBottomLeft(pill.first).dy, 844 - 20);
    // The list reaches the screen's edge, under the bar.
    expect(tester.getBottomLeft(find.byType(ChatTab)).dy, 844);
    expect(find.text('Ana Ruiz'), findsOneWidget);
    expect(find.text('Dispatchers'), findsOneWidget);

    await tester.tap(find.descendant(of: bar, matching: find.text('Groups')));
    await tester.pump();
    expect(find.text('Dispatchers'), findsOneWidget);
    expect(find.text('Ana Ruiz'), findsNothing, reason: 'groups only');
    expect(find.byKey(const ValueKey('chat-filter-groups')), findsNothing);
    expect(find.byTooltip('New group'), findsWidgets);

    await tester.tap(find.descendant(of: bar, matching: find.text('Calls')));
    await tester.pump();
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 50)),
    );
    await tester.pump();
    expect(find.byKey(const ValueKey('ezchat-calls')), findsOneWidget);
    expect(
      find.byKey(const ValueKey('ezchat-call-k1')),
      findsOneWidget,
      reason: 'the call from GET chat/calls',
    );
    expect(find.textContaining('Missed'), findsOneWidget);
    // History only: no Call or Video buttons (calls start in a chat).
    expect(find.byKey(const ValueKey('ezchat-calls-Call')), findsNothing);
    expect(find.byKey(const ValueKey('ezchat-calls-Video')), findsNothing);
    expect(find.byTooltip('Video'), findsNothing);

    await tester.tap(find.descendant(of: bar, matching: find.text('Chats')));
    await tester.pump();
    expect(find.text('Ana Ruiz'), findsOneWidget);

    await tester.tap(find.descendant(of: bar, matching: find.text('You')));
    await tester.runAsync(() => Future<void>.delayed(Duration.zero));
    await tester.pump();
    expect(find.byKey(const ValueKey('ezchat-you')), findsOneWidget);
    // EzBizi's own profile card, loaded from GET me/profile.
    expect(find.byKey(const ValueKey('ezchat-profile')), findsOneWidget);
    expect(find.widgetWithText(TextField, 'Dana'), findsOneWidget);
    await tester.dragUntilVisible(
      find.byKey(const ValueKey('ezchat-blocked')),
      find.byKey(const ValueKey('ezchat-you')),
      const Offset(0, -300),
    );
    expect(find.byKey(const ValueKey('ezchat-blocked')), findsOneWidget);
    // App Review 5.1.1(v), desk 11-30: Delete my account, above Sign out.
    await tester.pump();
    await tester.dragUntilVisible(
      find.byKey(const ValueKey('ezchat-sign-out')),
      find.byKey(const ValueKey('ezchat-you')),
      const Offset(0, -200),
    );
    expect(find.byKey(const ValueKey('ezchat-delete-account')), findsOneWidget);
    final delete = find.widgetWithText(OutlinedButton, 'Delete my account');
    expect(tester.widget<OutlinedButton>(delete).onPressed, isNotNull);
    expect(
      tester.getTopLeft(delete).dy,
      lessThan(
        tester.getTopLeft(find.byKey(const ValueKey('ezchat-sign-out'))).dy,
      ),
      reason: 'above Sign out',
    );
    await tester.pumpWidget(const SizedBox());
  });

  // Coexistence review 12-03: inside EzBizi on a wide window the bell stays
  // mounted, and EzChat took its notification clicks for good (nulled on the
  // way out). A click that is not a chat's goes to the bell, and the bell
  // has its clicks back once EzChat closes.
  testWidgets('EzChat passes other clicks on and gives them back', (
    tester,
  ) async {
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final api = ApiClient(
      client: MockClient((r) async {
        if (r.url.path.endsWith('/me')) {
          return _json({
            'data': {
              ..._me,
              'permissions': const ['phone.chat.view'],
            },
          });
        }
        if (r.url.path.endsWith('/me/deletion')) {
          return _json({
            'data': {'may_delete': true},
          });
        }
        return _json({'data': <Object>[]});
      }),
    );
    final session = Session(api);
    addTearDown(TokenStore.clear);
    await tester.runAsync(() => session.adopt('tok'));
    final bell = <String?>[];
    void bellClick(String? payload) => bell.add(payload);
    OsNotifications.onClick = bellClick;
    addTearDown(() => OsNotifications.onClick = null);

    await tester.pumpWidget(
      MaterialApp(home: EzChatHome(api: api, session: session)),
    );
    await tester.pump();
    OsNotifications.onClick!('lead:42');
    expect(bell, ['lead:42'], reason: 'the bell lost a click');

    await tester.pumpWidget(const SizedBox());
    expect(OsNotifications.onClick, bellClick, reason: 'not given back');
  });

  /// Audit 11-27: EzChat's sign-out revokes the server token, not only the
  /// local copy (the push withdrawal is PushRegistration.unregister's, tested
  /// with it).
  test('sign-out tells the server', () async {
    final posts = <String>[];
    final api = ApiClient(
      client: MockClient((r) async {
        if (r.method == 'POST') posts.add(r.url.path);
        return _json({'message': 'ok'});
      }),
    );
    addTearDown(TokenStore.clear);
    await Session(api).logOut();
    expect(posts.where((p) => p.endsWith('/auth/logout')), hasLength(1));
  });

  /// Jose 11-27: EzChat signs in with email and password only; it says so,
  /// and the server hands back a chat-only token.
  testWidgets('the EzChat sign-in asks for a chat-only token', (tester) async {
    LoginScreen.chatOnly = true;
    addTearDown(() => LoginScreen.chatOnly = false);
    Object? body;
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    final api = ApiClient(
      client: MockClient((r) async {
        if (r.url.path.endsWith('/auth/login')) {
          body = jsonDecode(r.body);
          return _json({'message': 'no'}, 401);
        }
        return _json({'message': 'no'}, 404);
      }),
    );
    await tester.pumpWidget(
      MaterialApp(
        home: LoginScreen(
          api: api,
          session: Session(api),
          onCreateAccount: () {},
        ),
      ),
    );
    await tester.enterText(find.byType(TextFormField).first, 'bar@example.com');
    await tester.enterText(find.byType(TextFormField).at(1), 'pw-123456');
    await tester.tap(find.byType(FilledButton).first);
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 100)),
    );
    await tester.pump();
    expect((body as Map?)?['app'], 'ezchat');
  });

  testWidgets('EzTech and EzCall name themselves at sign-in, remembered', (
    tester,
  ) async {
    // Jose 12-03: a companion's remembered session never ends on its own; the
    // server knows the app by this field.
    addTearDown(() {
      EzBiziTheme.isEzTech = false;
      EzBiziTheme.isEzCall = false;
    });
    for (final app in ['eztech', 'ezcall']) {
      EzBiziTheme.isEzTech = app == 'eztech';
      EzBiziTheme.isEzCall = app == 'ezcall';
      Object? body;
      tester.view.physicalSize = const Size(390, 844);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      final api = ApiClient(
        client: MockClient((r) async {
          if (r.url.path.endsWith('/auth/login')) {
            body = jsonDecode(r.body);
            return _json({'message': 'no'}, 401);
          }
          return _json({'message': 'no'}, 404);
        }),
      );
      await tester.pumpWidget(
        MaterialApp(
          home: LoginScreen(
            api: api,
            session: Session(api),
            onCreateAccount: () {},
          ),
        ),
      );
      await tester.enterText(
        find.byType(TextFormField).first,
        'bar@example.com',
      );
      await tester.enterText(find.byType(TextFormField).at(1), 'pw-123456');
      await tester.tap(find.byType(FilledButton).first);
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 100)),
      );
      await tester.pump();
      expect((body as Map?)?['app'], app);
      expect(
        (body as Map?)?['remember'],
        isTrue,
        reason: 'Keep me signed in is on by default',
      );
      await tester.pumpWidget(const SizedBox());
    }
  });

  /// The Android pass of EzChat (2026-11-25): "a reset link is on its way"
  /// showed in the red error box. It is good news and reads as a note.
  testWidgets('a sent reset link is a note, not an error', (tester) async {
    await pump(tester);
    await tester.tap(find.text('Forgot password?'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField).last, 'bar@example.com');
    await tester.tap(find.text('Send link'));
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 200)),
    );
    await tester.pumpAndSettle();

    expect(find.byKey(const ValueKey('login-notice')), findsOneWidget);
    expect(find.textContaining('reset link is on its way'), findsOneWidget);
    expect(find.byType(ErrorNote), findsNothing);
  });
}

http.Response _json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

const _me = {
  'id': 'u-1',
  'name': 'Bar Shoval',
  'email': 'bar@example.com',
  'has_avatar': false,
  'role': {'id': 'r', 'name': 'Tech'},
  'modules': <Object>[],
  'preferences': <String, dynamic>{},
  'organization': {
    'id': 'o',
    'name': 'Everdoors',
    'franchise_label': 'Franchise',
    'is_read_only': false,
  },
  'scope': {
    'type': 'organization',
    'id': 'o',
    'label': 'Everdoors',
    'path': ['Everdoors'],
  },
  'companies': <Object>[],
};
