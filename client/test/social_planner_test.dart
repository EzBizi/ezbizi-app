import 'dart:convert';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/session.dart';
import 'package:ezbizi_client/core/theme.dart';
import 'package:ezbizi_client/screens/marketing/social_media_tab.dart';
import 'package:ezbizi_client/widgets/side_panel.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// UI queue 199 (Rodrigo 01a1ef71 + 01a1ef57): Social is a planner that
/// opens on the calendar. A post sits on its SAVED send time, never on the
/// day it was written; a selected post opens beside the grid; the composer
/// keeps its draft when put away.
void main() {
  final now = DateTime.now();
  String two(int n) => n.toString().padLeft(2, '0');
  String wall(DateTime d, [int h = 9]) =>
      '${d.year}-${two(d.month)}-${two(d.day)} ${two(h)}:00:00';
  final first = DateTime(now.year, now.month, 1);
  final last = DateTime(now.year, now.month + 1, 0);

  Map<String, Object?> post(
    String id,
    String body,
    String status, {
    String? scheduledFor,
    DateTime? created,
  }) => {
    'id': id,
    'body': body,
    'has_media': false,
    'scheduled_for': scheduledFor,
    'created_at': (created ?? now).toUtc().toIso8601String(),
    'targets': [
      {
        'id': 't-$id',
        'connection_id': 'conn-2',
        'account': 'Everdoors Boards',
        'provider': 'pinterest',
        'provider_label': 'Pinterest',
        'status': status,
      },
    ],
  };

  final posts = [
    // Written on the 1st, going out on the last day: it sits on the last.
    post(
      'late',
      'Holiday hours',
      'scheduled',
      scheduledFor: wall(last, 18),
      created: first,
    ),
    // Held for approval WITH a time: Planned, on that day.
    post(
      'planned',
      'Inspection week',
      'awaiting_approval',
      scheduledFor: wall(last, 10),
      created: first,
    ),
    // Held with no time: on no day, under Needs attention.
    post('draft', 'Winter checklist', 'awaiting_approval', created: first),
  ];

  Future<void> pump(
    WidgetTester tester,
    Size size, {
    List<Map<String, Object?>>? served,
  }) async {
    tester.view.physicalSize = size;
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.reset);
    final api = ApiClient(
      client: MockClient((request) async {
        final path = request.url.path;
        Object body = {'data': <Object?>[]};
        if (path.endsWith('/me')) {
          body = {
            'data': {
              ..._me,
              'permissions': [
                'marketing.view',
                'marketing.edit',
                'marketing.dashboard.view',
                'marketing.compose.view',
                'marketing.calendar.view',
                'marketing.accounts.view',
              ],
            },
          };
        } else if (path.endsWith('/social/connections')) {
          body = {
            'data': [
              {
                'id': 'conn-2',
                'display_name': 'Everdoors Boards',
                'provider': 'pinterest',
                'provider_label': 'Pinterest',
                'can_publish': true,
                'status': 'connected',
              },
            ],
          };
        } else if (path.endsWith('/social/posts')) {
          body = {'data': served ?? posts};
        }
        return http.Response(
          jsonEncode(body),
          200,
          headers: {'content-type': 'application/json'},
        );
      }),
    );
    final session = Session(api);
    await tester.runAsync(() => session.adopt('tok'));
    await tester.pumpWidget(
      MaterialApp(
        theme: EzBiziTheme.light(),
        home: Scaffold(
          body: SocialMediaTab(
            api: api,
            session: session,
            pickMedia: () async => null,
            videoPlayer: (_) => null,
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  Finder on(DateTime day, String text) => find.descendant(
    of: find.byKey(Key('month-day-${day.day}')),
    matching: find.textContaining(text),
  );

  testWidgets('a post sits on its send time, never the day it was written; '
      'held with a time is Planned; held without one is under Needs '
      'attention', (tester) async {
    await pump(tester, const Size(1440, 1200));

    expect(on(last, 'Holiday hours'), findsOneWidget);
    if (first != last) expect(on(first, 'Holiday hours'), findsNothing);
    expect(on(last, 'Planned'), findsOneWidget);
    expect(find.textContaining('Winter checklist'), findsNothing);

    await tester.tap(find.byKey(const Key('plan-attention')));
    await tester.pumpAndSettle();
    expect(
      find.descendant(
        of: find.byKey(const Key('plan-attention-panel')),
        matching: find.text('Winter checklist'),
      ),
      findsOneWidget,
    );
  });

  testWidgets('a post opens beside the grid at 1440, and over it at 1055; '
      'closing keeps the month', (tester) async {
    for (final (width, docked) in [(1440.0, true), (1055.0, false)]) {
      await pump(tester, Size(width, 1200));
      await tester.tap(find.byKey(const ValueKey('plan-post-late')));
      await tester.pumpAndSettle();

      final inspector = find.byKey(const Key('plan-inspector'));
      final grid = find.byKey(const Key('month-grid'));
      expect(inspector, findsOneWidget);
      expect(grid, findsOneWidget);
      final beside =
          tester.getRect(grid).right <= tester.getRect(inspector).left;
      expect(beside, docked, reason: 'at $width');

      await tester.tap(
        find.descendant(of: inspector, matching: find.byTooltip('Close Post')),
      );
      await tester.pumpAndSettle();
      expect(inspector, findsNothing);
      expect(on(last, 'Holiday hours'), findsOneWidget);
      expect(tester.takeException(), isNull);
    }
  });

  testWidgets('the composer keeps its draft when put away, Esc closes it, and '
      'focus goes back to New post', (tester) async {
    await pump(tester, const Size(1440, 1200));
    final newPost = find.byKey(const ValueKey('tour-marketing-new-post'));

    await tester.tap(newPost);
    await tester.pumpAndSettle();
    final words = find.widgetWithText(TextField, 'What should go out?');
    await tester.enterText(words, 'Half a thought');
    await tester.pump();

    await tester.sendKeyEvent(LogicalKeyboardKey.escape);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('social-composer-close')), findsNothing);
    final button = tester.widget<FilledButton>(newPost);
    expect(button.focusNode?.hasFocus, isTrue);

    await tester.tap(newPost);
    await tester.pumpAndSettle();
    expect(tester.widget<TextField>(words).controller!.text, 'Half a thought');
  });

  testWidgets('the server’s state is the word: Past due, Published, and '
      'Approve says when it posts; the account says its company, button and '
      'health', (tester) async {
    final day = DateTime(now.year, now.month, 15);
    await pump(
      tester,
      const Size(1440, 1200),
      served: [
        {
          ...post(
            'due',
            'Fall sweep special',
            'scheduled',
            scheduledFor: wall(day, 9),
            created: first,
          ),
          'state': 'past_due',
        },
        {
          ...post(
            'went',
            'Thanks for a great season',
            'sent',
            scheduledFor: wall(day, 11),
            created: first,
          ),
          'state': 'sent',
        },
        {
          ...post(
            'plan',
            'Inspection week',
            'awaiting_approval',
            scheduledFor: wall(day, 13),
            created: first,
          ),
          'state': 'awaiting',
          'targets': [
            {
              'id': 't-plan',
              'connection_id': 'conn-2',
              'account': 'A-1 Chimney · Fort Lauderdale',
              'provider': 'google_business_profile',
              'provider_label': 'Google Business Profile',
              'status': 'awaiting_approval',
              'company': 'A-1 Chimney',
              'cta_type': 'LEARN_MORE',
              'cta_url': 'https://a-1chimney.com',
              'connection_status': 'broken',
            },
          ],
        },
      ],
    );

    expect(on(day, 'Past due'), findsOneWidget);
    expect(on(day, 'Planned'), findsOneWidget);
    expect(find.text('Published 1'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('plan-post-plan')));
    await tester.pumpAndSettle();
    expect(find.text('Approve for the planned time'), findsOneWidget);
    expect(
      tester
          .widget<Text>(
            find.byKey(const ValueKey('social-target-about-t-plan')),
          )
          .data,
      'A-1 Chimney · Button: Learn more · https://a-1chimney.com',
    );
    expect(
      find.byKey(const ValueKey('social-target-health-t-plan')),
      findsOneWidget,
    );
  });

  // Suggestion 01a231f4 (Rodrigo): one "View on" link per destination that
  // gave one, and a short reason where there is none.
  testWidgets('each published destination gets its own View on link, or '
      'the reason there is none', (tester) async {
    final day = DateTime(now.year, now.month, 15);
    Map<String, Object?> target(
      String id,
      String provider,
      String label, {
      String status = 'sent',
      String? url,
      String? reason,
    }) => {
      'id': id,
      'connection_id': 'conn-$id',
      'account': 'A-1 Chimney $label',
      'provider': provider,
      'provider_label': label,
      'status': status,
      'url': url,
      'link_reason': reason,
    };
    await pump(
      tester,
      const Size(1440, 1200),
      served: [
        {
          ...post(
            'multi',
            'Chimney day',
            'sent',
            scheduledFor: wall(day, 11),
            created: first,
          ),
          'state': 'sent',
          'targets': [
            target(
              'fb',
              'facebook_page',
              'Facebook',
              url: 'https://www.facebook.com/1_2',
            ),
            target(
              'li',
              'linkedin',
              'LinkedIn',
              url: 'https://www.linkedin.com/feed/update/urn:li:share:9/',
            ),
            target(
              'gbp',
              'google_business_profile',
              'Google Business Profile',
              reason: "Google Business Profile didn't return a link",
            ),
          ],
        },
      ],
    );

    await tester.tap(find.byKey(const ValueKey('plan-post-multi')));
    await tester.pumpAndSettle();

    expect(find.byKey(const ValueKey('social-target-view-fb')), findsOneWidget);
    expect(find.text('View on Facebook'), findsOneWidget);
    expect(find.byKey(const ValueKey('social-target-view-li')), findsOneWidget);
    expect(find.text('View on LinkedIn'), findsOneWidget);
    expect(find.byKey(const ValueKey('social-target-view-gbp')), findsNothing);
    expect(
      find.text("Google Business Profile didn't return a link"),
      findsOneWidget,
    );
  });

  // Mobile review 11-24: at iOS extra-extra-large text a phone day cell's
  // three lines overflowed its fixed 52 px. The cell grows with the text.
  testWidgets('a phone week fits at a large text size', (tester) async {
    tester.platformDispatcher.textScaleFactorTestValue = 1.6;
    addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
    await pump(tester, const Size(390, 844));
    expect(tester.takeException(), isNull);
  });

  // Mobile review 11-24, iPhone on its side: wide enough for the month grid
  // but ~220 px tall, and the grid overflowed. A short pane gets the phone's.
  testWidgets('a wide but short pane gets the week and the day', (
    tester,
  ) async {
    await pump(tester, const Size(874, 330));
    expect(tester.takeException(), isNull);
    expect(find.byKey(const Key('month-grid')), findsNothing);
    expect(
      find.byKey(Key('plan-phone-day-${now.month}-${now.day}')),
      findsOneWidget,
    );
  });

  testWidgets('a phone gets the week and the day, and a post opens over it', (
    tester,
  ) async {
    await pump(tester, const Size(390, 844));
    expect(find.byKey(const Key('month-grid')), findsNothing);
    expect(
      find.byKey(Key('plan-phone-day-${now.month}-${now.day}')),
      findsOneWidget,
    );
    expect(find.byKey(const Key('plan-attention')), findsOneWidget);
    expect(tester.takeException(), isNull);

    // The month's last day is in a later week unless this is that week.
    final lastDay = find.byKey(Key('plan-phone-day-${last.month}-${last.day}'));
    while (lastDay.evaluate().isEmpty) {
      await tester.tap(find.byTooltip('Next week'));
      await tester.pumpAndSettle();
    }
    await tester.tap(lastDay);
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('plan-row-late')));
    await tester.pumpAndSettle();
    expect(find.byType(SidePanel), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}

const _me = {
  'id': 'u-1',
  'name': 'Jose Silva',
  'email': 'jose@example.com',
  'has_avatar': false,
  'role': {'id': 'role-1', 'name': 'Administrator'},
  // Newsletter is a MODULE with its own grant, not a slice of marketing.view,
  // so the default fixture holds both — a role that reaches the tab in
  // production holds both too.
  'permissions': ['marketing.view', 'newsletter.view'],
  'modules': [
    {
      'key': 'marketing',
      'label': 'Marketing',
      'available': true,
      'reachable': true,
    },
    {
      'key': 'newsletter',
      'label': 'Newsletter',
      'parent': 'marketing',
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
  'companies': <Map<String, Object?>>[],
  'franchises': <Map<String, Object?>>[],
};
