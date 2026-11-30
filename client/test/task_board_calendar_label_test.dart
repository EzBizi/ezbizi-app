import 'package:ezbizi_client/screens/task_board_plan_views.dart';
import 'package:flutter_test/flutter_test.dart';

/// Row 79 (Jose 11-30): calendar items read name · Workiz job # · person.
void main() {
  test('the Workiz number goes after the name, before the person', () {
    expect(
      calendarLabel('Jeff Robine · Yhav', '24987'),
      'Jeff Robine · #24987 · Yhav',
    );
    expect(calendarLabel('Jeff Robine', '#24987'), 'Jeff Robine · #24987');
  });

  test('no number, or one already in the title: the title as it is', () {
    expect(calendarLabel('Jeff Robine · Yhav', null), 'Jeff Robine · Yhav');
    expect(calendarLabel('Jeff Robine · Yhav', '  '), 'Jeff Robine · Yhav');
    expect(
      calendarLabel('Job #300894261 - Katelyn', '300894261'),
      'Job #300894261 - Katelyn',
    );
  });
}
