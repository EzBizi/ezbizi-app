import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/phone/chat/chat_tab.dart';
import 'package:ezbizi_client/screens/phone/chat/chat_thread.dart';
import 'package:ezbizi_client/screens/phone_screen.dart';
import 'package:ezbizi_client/widgets/tab_bar_like.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/gestures.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Chat: EzBizi's own WhatsApp between EzBizi accounts (Jose, 2026-11-25).
void main() {
  testWidgets('Chat is a Communication tab for whoever holds phone.chat.view', (
    tester,
  ) async {
    final fake = _Fake();
    await _pump(tester, fake, screen: true);
    final labels = tester.widget<TabBarLike>(find.byType(TabBarLike)).labels;
    expect(labels.map((l) => l.$1), contains('Chat'));
  });

  testWidgets(
    'desktop: list and thread side by side, a message sends with Enter-free Send and shows ticks',
    (tester) async {
      final fake = _Fake();
      await _pump(tester, fake);

      // WhatsApp's two panes: the list, and a welcome until a chat is open.
      expect(find.byKey(const ValueKey('chat-search')), findsOneWidget);
      expect(find.text('EzBizi Chat'), findsOneWidget);
      expect(find.byKey(const ValueKey('chat-unread-c-1')), findsOneWidget);
      expect(find.byKey(const ValueKey('ticks-read')), findsOneWidget);

      await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
      await tester.pumpAndSettle();
      expect(find.byType(ChatThread), findsOneWidget);
      expect(_inThread('Is the van back?'), findsOneWidget);
      expect(_inThread('online'), findsOneWidget);
      // The list is still drawn beside it.
      expect(find.byKey(const ValueKey('chat-row-c-1')), findsOneWidget);

      await tester.enterText(
        find.byKey(const ValueKey('chat-input')),
        'Ten minutes',
      );
      await tester.pump();
      await tester.tap(find.byKey(const ValueKey('chat-send')));
      await tester.pumpAndSettle();

      expect(fake.sent.single['body'], 'Ten minutes');
      expect(_inThread('Ten minutes'), findsOneWidget);
      expect(find.byKey(const ValueKey('ticks-sent')), findsOneWidget);
    },
  );

  testWidgets('phone: one pane at a time, back returns to the list in place', (
    tester,
  ) async {
    final fake = _Fake();
    await _pump(tester, fake, size: const Size(390, 800));

    expect(find.byKey(const ValueKey('chat-new')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-row-c-1')), findsNothing);
    expect(find.text('Is the van back?'), findsOneWidget);

    await tester.tap(find.byTooltip('Back'));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-row-c-1')), findsOneWidget);
  });

  // Jose 11-28: no canned replies ("we dont need the templates"). The
  // composer is WhatsApp's: + | field with the emoji inside | camera | mic.
  for (final phone in [true, false]) {
    testWidgets(
      'no quick replies; the composer is WhatsApp\'s on a ${phone ? 'phone' : 'desk'}',
      (tester) async {
        final fake = _Fake();
        await _pump(
          tester,
          fake,
          size: phone ? const Size(390, 800) : const Size(1280, 900),
        );
        await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
        await tester.pumpAndSettle();
        expect(find.text('On my way'), findsNothing);
        expect(find.byKey(const ValueKey('chat-mic-hold')), findsOneWidget);
        expect(
          find.descendant(
            of: find.byKey(const ValueKey('chat-input')),
            matching: find.byKey(const ValueKey('chat-emoji')),
          ),
          findsOneWidget,
          reason: 'the emoji button sits inside the field',
        );
        expect(find.byKey(const ValueKey('chat-wallpaper')), findsOneWidget);
        expect(
          find.byKey(const ValueKey('chat-call-menu')),
          phone ? findsOneWidget : findsNothing,
        );
      },
    );
  }

  // Design 213 B1 (Chat 9820ac23a): a chat tied to a job says which, and
  // the Jobs chip keeps only those.
  for (final tied in [true, false]) {
    testWidgets(
      'a chat ${tied ? 'tied to a job shows it and stays' : 'of no job leaves'} '
      'under the Jobs chip',
      (tester) async {
        final fake = _Fake();
        fake.chats.first['job'] = tied
            ? {'id': 'j-1', 'number': 'JOB-05112', 'city': 'Hartford'}
            : null;
        await _pump(tester, fake, size: const Size(390, 800));
        expect(
          find.text('JOB-05112 · Hartford'),
          tied ? findsOneWidget : findsNothing,
        );
        await tester.tap(find.byKey(const ValueKey('chat-filter-jobs')));
        await tester.pumpAndSettle();
        expect(
          find.byKey(const ValueKey('chat-row-c-1')),
          tied ? findsOneWidget : findsNothing,
        );
      },
    );
  }

  testWidgets('Link to job: search, pick, and the chat says its job', (
    tester,
  ) async {
    final fake = _Fake()..jobsView = true;
    await _pump(tester, fake, size: const Size(390, 800));
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('Menu').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-menu-job')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-job-picker')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('chat-job-j-1')));
    await tester.pumpAndSettle();
    expect(fake.jobLinks, ['j-1']);
    await tester.tap(find.byTooltip('Back'));
    await tester.pumpAndSettle();
    expect(find.text('JOB-05112 · Hartford'), findsOneWidget);
  });

  testWidgets('without jobs.view there is no Link to job', (tester) async {
    final fake = _Fake();
    await _pump(tester, fake, size: const Size(390, 800));
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();
    await tester.tap(find.byTooltip('Menu').last);
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-menu-job')), findsNothing);
  });

  testWidgets('a reply carries reply_to_id and the quote is drawn', (
    tester,
  ) async {
    final fake = _Fake();
    await _pump(tester, fake);
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();

    await tester.longPress(_inThread('Is the van back?'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Reply').last);
    await tester.pumpAndSettle();
    await tester.enterText(find.byKey(const ValueKey('chat-input')), 'Yes');
    await tester.pump();
    await tester.tap(find.byKey(const ValueKey('chat-send')));
    await tester.pumpAndSettle();

    expect(fake.sent.single['reply_to_id'], 'm-1');
  });

  // Phone/UI-UX 12-04: a SelectionArea per bubble crashed the web build
  // (its registrar null-checked bubbles the list was mounting or tearing
  // down). The text is SelectableText, and a link in it still opens.
  testWidgets(
    'desk bubbles select without a SelectionArea; a link still opens',
    (tester) async {
      debugDefaultTargetPlatformOverride = TargetPlatform.windows;
      addTearDown(() => debugDefaultTargetPlatformOverride = null);
      final launched = <Object?>[];
      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        const MethodChannel('plugins.flutter.io/url_launcher'),
        (call) async {
          launched.add(call.arguments);
          return true;
        },
      );
      final fake = _Fake();
      fake.thread.add(fake.message('m-2', 'Photos at https://example.com/van'));
      await _pump(tester, fake);
      await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
      await tester.pumpAndSettle();

      expect(find.byType(SelectionArea), findsNothing);
      expect(find.byKey(const ValueKey('chat-select-m-2')), findsOneWidget);
      // SelectableText draws through an editable: tap the link's own letters.
      final editable = tester.allRenderObjects
          .whereType<RenderEditable>()
          .firstWhere((r) => r.text!.toPlainText().contains('example.com'));
      final at = editable.text!.toPlainText().indexOf('example.com') + 3;
      final caret = editable.getLocalRectForCaret(TextPosition(offset: at));
      await tester.tapAt(editable.localToGlobal(caret.center));
      // A single tap resolves once the double-tap (reply) window has passed.
      await tester.pump(kDoubleTapTimeout + const Duration(milliseconds: 50));
      await tester.runAsync(() => Future<void>.delayed(Duration.zero));
      await tester.pump();
      expect(launched.toString(), contains('https://example.com/van'));

      tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        const MethodChannel('plugins.flutter.io/url_launcher'),
        null,
      );
      await tester.pumpWidget(const SizedBox());
      debugDefaultTargetPlatformOverride = null;
    },
  );

  // Jose 12-03: the doodle wallpaper stays inside the thread pane; it painted
  // past its left edge into the list's divider on a wide layout.
  for (final phone in [false, true]) {
    testWidgets('the wallpaper is clipped to the thread pane (phone: $phone)', (
      tester,
    ) async {
      final fake = _Fake();
      await _pump(
        tester,
        fake,
        size: phone ? const Size(390, 800) : const Size(1280, 900),
      );
      await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
      await tester.pumpAndSettle();
      final paper = find.byKey(const ValueKey('chat-wallpaper'));
      final size = tester.getSize(paper);
      expect(paper, paints..clipRect(rect: Offset.zero & size));
    });
  }

  // UI-UX 12-02: inside EzChat the empty conversation pane says EzChat.
  testWidgets('the empty pane is named for the app it is in', (tester) async {
    EzBiziTheme.isEzChat = true;
    addTearDown(() => EzBiziTheme.isEzChat = false);
    await _pump(tester, _Fake());
    expect(find.text('EzChat'), findsOneWidget);
    expect(find.text('EzBizi Chat'), findsNothing);
  });

  // Bar 01a238ee: copy a message. On a phone, long-press then Copy; the sheet
  // scrolls, so its last action stays reachable on a small screen.
  testWidgets('phone: long-press, Copy puts the message on the clipboard', (
    tester,
  ) async {
    String? copied;
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied = (call.arguments as Map)['text'] as String?;
        }
        return null;
      },
    );
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        SystemChannels.platform,
        null,
      ),
    );
    final fake = _Fake();
    await _pump(tester, fake, size: const Size(390, 800));
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();

    await tester.longPress(_inThread('Is the van back?'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Delete').last);
    await tester.pumpAndSettle();
    expect(find.text('Delete').last.hitTestable(), findsOneWidget);
    await tester.ensureVisible(find.text('Copy').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Copy').last);
    await tester.pump();
    expect(copied, 'Is the van back?');
    expect(find.text('Copied'), findsOneWidget);
  });

  // Bar 01a238ee: with a mouse, part of a message can be selected and copied;
  // right-click is still the message menu.
  testWidgets('desk: select part of a message; right-click is the menu', (
    tester,
  ) async {
    String? copied;
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied = (call.arguments as Map)['text'] as String?;
        }
        return null;
      },
    );
    addTearDown(
      () => tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
        SystemChannels.platform,
        null,
      ),
    );
    // A mouse-first platform: Windows here (and the web on it).
    debugDefaultTargetPlatformOverride = TargetPlatform.windows;
    final fake = _Fake();
    await _pump(tester, fake);
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-select-m-1')), findsOneWidget);

    // Drag across the text from its left edge, then Ctrl+C.
    final text = _inThread('Is the van back?');
    final start = tester.getTopLeft(text) + const Offset(1, 8);
    final end = tester.getTopRight(text) + const Offset(-1, 8);
    final mouse = await tester.startGesture(
      start,
      kind: PointerDeviceKind.mouse,
    );
    await tester.pump();
    await mouse.moveTo(end);
    await tester.pump();
    await mouse.up();
    await tester.pumpAndSettle();
    await tester.sendKeyDownEvent(LogicalKeyboardKey.controlLeft);
    await tester.sendKeyEvent(LogicalKeyboardKey.keyC);
    await tester.sendKeyUpEvent(LogicalKeyboardKey.controlLeft);
    await tester.pump();
    expect(copied, isNotNull, reason: 'the selection was copied');
    expect('Is the van back?'.contains(copied!), isTrue);
    expect(copied!.length, greaterThan(4));

    await tester.tap(
      text,
      buttons: kSecondaryMouseButton,
      kind: PointerDeviceKind.mouse,
    );
    await tester.pumpAndSettle();
    expect(
      find.text('Copy'),
      findsOneWidget,
      reason: 'our menu, not the text one',
    );
    await tester.pumpWidget(const SizedBox());
    debugDefaultTargetPlatformOverride = null;
  });

  // Desk 11-27: @mentions. Typing @ in a group lists its people; picking one
  // writes the name and sends their id.
  testWidgets('@ in a group picks a person and sends the mention', (
    tester,
  ) async {
    final fake = _Fake()
      ..members = [
        {'id': 'u-1', 'name': 'Jose Silva'},
        {'id': 'u-2', 'name': 'Ana Ruiz'},
      ];
    fake.chats.first['type'] = 'group';
    fake.chats.first['name'] = 'Crew';
    await _pump(tester, fake);
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();

    await tester.enterText(find.byKey(const ValueKey('chat-input')), 'ask @An');
    await tester.pump();
    expect(find.byKey(const ValueKey('chat-mention-picker')), findsOneWidget);
    expect(
      find.byKey(const ValueKey('chat-mention-u-1')),
      findsNothing,
      reason: 'never myself',
    );
    await tester.tap(find.byKey(const ValueKey('chat-mention-u-2')));
    await tester.pump();
    expect(
      tester
          .widget<TextField>(find.byKey(const ValueKey('chat-input')))
          .controller!
          .text,
      'ask @Ana Ruiz ',
    );
    await tester.tap(find.byKey(const ValueKey('chat-send')));
    await tester.pumpAndSettle();

    expect(fake.sent.single['mentions'], ['u-2']);
  });

  // App Review 1.2 (11-28): long-press Report, with Block; the blocked chat
  // offers Unblock instead of the composer, and Unblock brings it back.
  testWidgets('report and block a colleague from a message, then unblock', (
    tester,
  ) async {
    final fake = _Fake();
    await _pump(tester, fake);
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();

    await tester.longPress(_inThread('Is the van back?'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Report').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('Spam'));
    await tester.tap(find.byKey(const ValueKey('chat-report-block')));
    await tester.pump();
    await tester.tap(find.byKey(const ValueKey('chat-report-send')));
    await tester.pumpAndSettle();

    expect(fake.reports.single, {'id': 'm-1', 'reason': 'spam', 'block': true});
    expect(find.byKey(const ValueKey('chat-blocked-bar')), findsOneWidget);
    expect(find.byKey(const ValueKey('chat-input')), findsNothing);

    // The 'Reported and blocked' note covers the bar until it goes.
    await tester.pump(const Duration(seconds: 5));
    await tester.pumpAndSettle();
    await tester.tap(find.text('You blocked Ana Ruiz. Tap to unblock.'));
    await tester.pumpAndSettle();
    expect(fake.unblocked, ['u-2']);
    expect(find.byKey(const ValueKey('chat-input')), findsOneWidget);
  });

  // Desk 11-28: Block from the 1:1 menu; Unblock from Blocked contacts.
  testWidgets('block from the chat menu, unblock from Blocked contacts', (
    tester,
  ) async {
    final fake = _Fake();
    await _pump(tester, fake);
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();

    await tester.tap(find.byTooltip('Menu').last);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-menu-block')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-block-confirm')));
    await tester.pumpAndSettle();
    expect(fake.blocked, ['u-2']);

    await tester.tap(find.byTooltip('Menu').first);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-menu-blocked')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-blocked-list')), findsOneWidget);
    await tester.tap(find.byKey(const ValueKey('chat-unblock-u-2')));
    await tester.pumpAndSettle();
    expect(fake.unblocked, ['u-2']);
    expect(find.text('You have not blocked anyone.'), findsOneWidget);
  });

  // Jose's WhatsApp reference (11-28): All / Unread / Favorites / Groups.
  testWidgets('the Favorites chip shows only favorite chats', (tester) async {
    final fake = _Fake();
    fake.chats[1]['favorite'] = true;
    await _pump(tester, fake, size: const Size(390, 800));
    await tester.tap(find.byKey(const ValueKey('chat-filter-favorites')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-row-c-2')), findsOneWidget);
    expect(find.byKey(const ValueKey('chat-row-c-1')), findsNothing);
  });

  // Group info as WhatsApp: Members (role line, Admin, member changes),
  // Media, Settings.
  testWidgets('group info splits into Members, Media and Settings', (
    tester,
  ) async {
    final fake = _Fake()
      ..members = [
        {
          'id': 'u-1',
          'name': 'Jose Silva',
          'is_admin': true,
          'role': 'Administrator',
        },
        {
          'id': 'u-2',
          'name': 'Ana Ruiz',
          'is_admin': false,
          'role': 'Dispatcher',
        },
      ];
    fake.chats.first['type'] = 'group';
    fake.chats.first['name'] = 'Crew';
    await _pump(tester, fake, size: const Size(390, 800));
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-header')));
    await tester.pumpAndSettle();

    expect(find.byKey(const ValueKey('chat-info-sections')), findsOneWidget);
    expect(find.text('Dispatcher'), findsOneWidget);
    expect(find.text('Admin'), findsOneWidget);
    expect(find.byKey(const ValueKey('chat-exit-group')), findsNothing);

    await tester.ensureVisible(
      find.byKey(const ValueKey('chat-member-changes')),
    );
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-member-changes')));
    await tester.pumpAndSettle();
    expect(find.text('You added Ana Ruiz'), findsOneWidget);
    await tester.tap(find.text('Done'));
    await tester.pumpAndSettle();

    await tester.ensureVisible(find.text('Settings'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Settings'));
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.byKey(const ValueKey('chat-exit-group')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-exit-group')), findsOneWidget);
  });

  // Jose's iPhone, 12-01: a voice note saved with its seconds as text ("3")
  // threw `as int` and greyed the whole chat. Text or number, it draws; and
  // a message that cannot be drawn says so in its place, the rest stays.
  for (final seconds in <Object>['3', 3]) {
    testWidgets(
      'a sent voice note draws with seconds as ${seconds.runtimeType}',
      (tester) async {
        final fake = _Fake();
        fake.thread.add({
          ...fake.message('m-v', ''),
          'kind': 'voice',
          'body': null,
          'meta': {'seconds': seconds},
          'attachment': {
            'id': 'a-1',
            'name': 'voice.m4a',
            'mime': 'audio/x-m4a',
          },
        });
        await _pump(tester, fake, size: const Size(390, 800));
        await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
        await tester.pumpAndSettle();
        expect(
          find.byKey(const ValueKey('chat-voice-play-a-1')),
          findsOneWidget,
        );
        expect(find.text('0:03'), findsOneWidget);
        expect(find.text("Couldn't show this message"), findsNothing);
        expect(tester.takeException(), isNull);
      },
    );
  }

  testWidgets('one message that cannot be drawn does not grey the chat', (
    tester,
  ) async {
    final fake = _Fake();
    fake.thread.add({
      ...fake.message('m-bad', ''),
      'kind': 'voice',
      'meta': 'not a map',
      'attachment': {'id': 'a-2'},
    });
    await _pump(tester, fake, size: const Size(390, 800));
    await tester.tap(find.byKey(const ValueKey('chat-row-c-1')));
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('chat-broken-m-bad')), findsOneWidget);
    expect(find.text("Couldn't show this message"), findsOneWidget);
    expect(
      _inThread('Is the van back?'),
      findsOneWidget,
      reason: 'the rest stays',
    );
    expect(find.byKey(const ValueKey('chat-input')), findsOneWidget);
    // Reported, so it reaches client_issues.
    expect(tester.takeException(), isA<TypeError>());
  });

  testWidgets('a new group picks people, then a name, and opens', (
    tester,
  ) async {
    final fake = _Fake();
    await _pump(tester, fake);

    await tester.tap(find.byKey(const ValueKey('chat-new-desk')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-new-group')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-person-u-3')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('chat-group-next')));
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byKey(const ValueKey('chat-group-name')),
      'NJ crew',
    );
    await tester.tap(find.byKey(const ValueKey('chat-group-create')));
    await tester.pumpAndSettle();

    expect(fake.groups.single, {
      'name': 'NJ crew',
      'user_ids': ['u-3'],
    });
  });
}

Finder _inThread(String text) =>
    find.descendant(of: find.byType(ChatThread), matching: find.text(text));

class _Fake {
  final sent = <Map<String, dynamic>>[];
  final groups = <Map<String, dynamic>>[];
  final jobLinks = <Object?>[];
  final reports = <Map<String, Object?>>[];
  final unblocked = <String>[];
  final blocked = <String>[];
  var jobsView = false;
  var members = <Object>[];

  final chats = <Map<String, Object?>>[
    {
      'id': 'c-1',
      'type': 'direct',
      'name': 'Ana Ruiz',
      'user_id': 'u-2',
      'member_count': 2,
      'member_names': <String>[],
      'online': true,
      'last_seen': null,
      'last': {
        'id': 'm-1',
        'kind': 'text',
        'text': 'Is the van back?',
        'mine': false,
        'sender_name': 'Ana Ruiz',
        'sent_at': DateTime.now().toUtc().toIso8601String(),
        'deleted': false,
        'status': null,
      },
      'unread': 1,
      'marked_unread': false,
      'pinned': false,
      'archived': false,
      'muted': false,
    },
    {
      'id': 'c-2',
      'type': 'direct',
      'name': 'Eve Long',
      'user_id': 'u-3',
      'member_count': 2,
      'member_names': <String>[],
      'online': false,
      'last_seen': null,
      'last': {
        'id': 'm-9',
        'kind': 'text',
        'text': 'Done',
        'mine': true,
        'sender_name': 'You',
        'sent_at': DateTime.now().toUtc().toIso8601String(),
        'deleted': false,
        'status': 'read',
      },
      'unread': 0,
      'marked_unread': false,
      'pinned': false,
      'archived': false,
      'muted': false,
    },
  ];

  Map<String, Object?> message(String id, String body, {bool mine = false}) => {
    'id': id,
    'chat_id': 'c-1',
    'kind': 'text',
    'body': body,
    'mine': mine,
    'sender_id': mine ? 'u-1' : 'u-2',
    'sender_name': mine ? 'Jose Silva' : 'Ana Ruiz',
    'sent_at': DateTime.now().toUtc().toIso8601String(),
    'edited': false,
    'deleted': false,
    'forwarded': false,
    'meta': null,
    'starred': false,
    'reactions': <Object>[],
    'status': mine ? 'sent' : null,
    'reply_to': null,
    'attachment': null,
  };

  late final thread = <Map<String, Object?>>[
    message('m-1', 'Is the van back?'),
  ];

  Future<http.Response> handle(http.Request request) async {
    if (request.url.path.endsWith('/jobs')) {
      return _json({
        'data': [
          {
            'id': 'j-1',
            'number': 'JOB-05112',
            'title': 'Chimney liner',
            'status_label': 'Scheduled',
            'customer': {'name': 'Pat Lee'},
          },
        ],
      });
    }
    if (request.url.path.endsWith('/chat/chats/c-1/job')) {
      final job = (jsonDecode(request.body) as Map)['job_id'];
      jobLinks.add(job);
      chats.first['job'] = job == null
          ? null
          : {'id': job, 'number': 'JOB-05112', 'city': 'Hartford'};
      return _json({'data': chats.first});
    }
    final path = request.url.path;
    final method = request.method;
    if (path.endsWith('/changes') && method == 'GET') {
      return _json({
        'data': [
          {
            'id': 's-1',
            'event': 'added',
            'by_id': 'u-1',
            'by': 'Jose Silva',
            'user_id': 'u-2',
            'name': 'Ana Ruiz',
            'at': '2026-11-28T10:00:00Z',
          },
        ],
      });
    }
    if (path.endsWith('/report') && method == 'POST') {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      reports.add({
        'id': path.split('/').reversed.elementAt(1),
        'reason': body['reason'],
        'block': body['block'],
      });
      if (body['block'] == true) chats.first['blocked'] = true;
      return _json({'ok': true}, 201);
    }
    if (path.contains('/chat/blocks/') && method == 'DELETE') {
      final id = path.split('/').last;
      unblocked.add(id);
      blocked.remove(id);
      chats.first['blocked'] = false;
      return _json({'ok': true});
    }
    if (path.endsWith('/chat/blocks') && method == 'POST') {
      blocked.add('${(jsonDecode(request.body) as Map)['user_id']}');
      chats.first['blocked'] = true;
      return _json({'ok': true}, 201);
    }
    if (path.endsWith('/chat/blocks') && method == 'GET') {
      return _json({
        'data': [
          for (final id in blocked) {'id': id, 'name': 'Ana Ruiz'},
        ],
      });
    }
    if (path.endsWith('/me')) {
      return _json({
        'data': {
          ..._me,
          'permissions': [
            'phone.view',
            'phone.chat.view',
            if (jobsView) 'jobs.view',
          ],
        },
      });
    }
    if (path.endsWith('/chat/pulse')) {
      return _json({
        'data': {'rev': 'r1', 'typing': <String, Object>{}},
      });
    }
    if (path.endsWith('/chat/contacts')) {
      return _json({
        'data': [
          {
            'id': 'u-2',
            'name': 'Ana Ruiz',
            'email': 'ana@x.test',
            'online': true,
          },
          {
            'id': 'u-3',
            'name': 'Eve Long',
            'email': 'eve@x.test',
            'online': false,
          },
        ],
      });
    }
    if (path.endsWith('/chat/chats') && method == 'GET') {
      return _json({'data': chats});
    }
    if (path.endsWith('/chat/chats') && method == 'POST') {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      groups.add(body);
      chats.add({
        ...chats.first,
        'id': 'c-9',
        'type': 'group',
        'name': body['name'],
        'user_id': null,
      });
      return _json({
        'data': {'id': 'c-9', 'type': 'group', 'name': body['name']},
      }, 201);
    }
    if (path.endsWith('/chat/chats/c-1/messages') && method == 'GET') {
      return _json({'data': thread, 'has_more': false});
    }
    if (path.endsWith('/chat/chats/c-9/messages') && method == 'GET') {
      return _json({'data': <Object>[], 'has_more': false});
    }
    if (path.endsWith('/chat/chats/c-1/messages') && method == 'POST') {
      final body = jsonDecode(request.body) as Map<String, dynamic>;
      sent.add(body);
      final row = message(
        'm-${thread.length + 1}',
        '${body['body']}',
        mine: true,
      );
      thread.add(row);
      return _json({'data': row}, 201);
    }
    if (path.contains('/chat/chats/') && method == 'GET') {
      return _json({
        'data': {...chats.first, 'members': members, 'i_am_admin': false},
      });
    }
    if (path.contains('/users/') && path.endsWith('/avatar')) {
      return http.Response('', 404);
    }
    return _json({'message': 'Unexpected $method $path'}, 500);
  }
}

Future<void> _pump(
  WidgetTester tester,
  _Fake fake, {
  Size size = const Size(1280, 900),
  bool screen = false,
}) async {
  tester.view.physicalSize = size;
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.reset);

  final api = ApiClient(client: MockClient(fake.handle));
  final session = Session(api);
  await tester.runAsync(() => session.adopt('tok'));

  await tester.pumpWidget(
    MaterialApp(
      theme: EzBiziTheme.light(),
      home: Scaffold(
        body: screen
            ? PhoneScreen(api: api, session: session)
            : ChatTab(api: api, session: session),
      ),
    ),
  );
  await tester.pumpAndSettle();
  // The pulse timer is periodic; stop the tree so the test can end.
  addTearDown(() => tester.pumpWidget(const SizedBox()));
}

http.Response _json(Object body, [int status = 200]) => http.Response(
  jsonEncode(body),
  status,
  headers: {'content-type': 'application/json'},
);

const _me = {
  'id': 'u-1',
  'name': 'Jose Silva',
  'email': 'jose@example.com',
  'has_avatar': false,
  'role': {'id': 'role-1', 'name': 'Staff'},
  'modules': [
    {
      'key': 'phone',
      'label': 'Communication',
      'available': true,
      'reachable': true,
    },
  ],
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
  'companies': [
    {'id': 'co-1', 'name': 'Connecticut', 'parent_company_id': null},
  ],
};
