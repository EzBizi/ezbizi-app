import 'package:ezbizi_client/main.dart';
import 'package:ezbizi_client/widgets/notification_bell.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

/// Analorena 12-03: unread tags show as a count on the Task Board's icon.
void main() {
  testWidgets('the Task Board icon counts unread tags, others do not', (
    tester,
  ) async {
    const tasks = Destination(
      'Task Board',
      Icons.view_kanban_outlined,
      SizedBox(),
      id: 'tasks',
    );
    const jobs = Destination('Jobs', Icons.work, SizedBox(), id: 'jobs');
    unreadMentions.value = 0;
    await tester.pumpWidget(
      MaterialApp(home: Row(children: [moduleIcon(tasks), moduleIcon(jobs)])),
    );
    expect(find.text('2'), findsNothing);
    unreadMentions.value = 2;
    await tester.pump();
    expect(find.text('2'), findsOneWidget);
    expect(find.byKey(const ValueKey('tasks-mention-badge')), findsOneWidget);
    unreadMentions.value = 0;
  });
}
