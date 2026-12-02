import 'package:ezbizi_client/core/deep_links.dart';
import 'package:flutter_test/flutter_test.dart';

/// /jobs/{id}, /leads/{id} and /customers/{id} name one record (monday port,
/// 2026-11-09); anything else under those modules names none.
void main() {
  test('a record path becomes a link to that record', () {
    for (final (path, module, type) in [
      ('/jobs/j-1', 'jobs', 'job'),
      ('/leads/j-1', 'leads', 'lead'),
      ('/customers/j-1', 'customers', 'customer'),
    ]) {
      final link = DeepLinks.fromUri(Uri.parse('https://app.test$path'))!;
      expect((link.module, link.type, link.id), (module, type, 'j-1'));
    }
  });

  test('a bare module path or a third segment is not a record', () {
    expect(DeepLinks.fromUri(Uri.parse('https://app.test/jobs')), isNull);
    expect(DeepLinks.fromUri(Uri.parse('https://app.test/jobs/1/x')), isNull);
    expect(DeepLinks.fromUri(Uri.parse('https://app.test/notes/1')), isNull);
  });

  test('a task link, from the task panel Copy link, is a record', () {
    final link = DeepLinks.fromUri(Uri.parse('https://app.test/tasks/t1'))!;
    expect((link.module, link.type, link.id), ('tasks', 'task', 't1'));
  });

  test('Ez AI: a module path with values is a filter, a tab link keeps its '
      'values', () {
    final filter = DeepLinks.fromUri(
      Uri.parse('https://app.test/jobs?search=Smith&status=Submitted'),
    )!;
    expect((filter.module, filter.type), ('jobs', 'filter'));
    expect(filter.params, {'search': 'Smith', 'status': 'Submitted'});

    final tab = DeepLinks.fromUri(
      Uri.parse(
        'https://app.test/reports?tab=jobs&label=Overview&from=2026-11-23&to=2026-11-29',
      ),
    )!;
    expect((tab.module, tab.type, tab.id), ('reports', 'tab', 'jobs'));
    expect(tab.params, {'from': '2026-11-23', 'to': '2026-11-29'});

    // A Leads source tab is not a lead id.
    final leads = DeepLinks.fromUri(
      Uri.parse('https://app.test/leads?tab=local_services'),
    )!;
    expect((leads.type, leads.id), ('tab', 'local_services'));
  });
}
