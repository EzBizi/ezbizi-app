import 'dart:async';

import 'package:ezbizi_client/core/api_client.dart';
import 'package:ezbizi_client/core/monitoring_heartbeat.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

/// Desk 12-01: four desktop agents went silent at the 0689 switch with the
/// process still running. Whatever stopped them, a request the server never
/// answers must not wait for ever: it fails like any unreachable call, does
/// not sign anybody out, and the next beat still goes out.
void main() {
  late Duration saved;
  setUp(() {
    saved = ApiClient.requestTimeout;
    ApiClient.requestTimeout = const Duration(milliseconds: 50);
  });
  tearDown(() => ApiClient.requestTimeout = saved);

  test('a request that never completes fails as unreachable, without a sign-out', () async {
    final api = ApiClient(client: MockClient((_) => Completer<http.Response>().future));
    var signedOut = false;
    api.onUnauthorized = () => signedOut = true;

    final res = await api.post('/monitoring/heartbeat', {}).timeout(
      const Duration(seconds: 2),
      onTimeout: () => fail('the request was still waiting after 2 s'),
    );

    expect(res.statusCode, 0);
    expect(signedOut, isFalse);
  });

  test('after a beat that hangs, the next beat still goes out', () async {
    var calls = 0;
    final answered = Completer<void>();
    final api = ApiClient(
      client: MockClient((req) {
        if (!req.url.path.endsWith('/monitoring/heartbeat')) {
          return Future.value(http.Response('{}', 200));
        }
        calls++;
        if (calls == 1) return Completer<http.Response>().future; // hangs
        if (!answered.isCompleted) answered.complete();
        return Future.value(http.Response('', 204));
      }),
    );
    final beat = MonitoringHeartbeat(
      api,
      interval: const Duration(milliseconds: 100),
      readSpecs: () async => null,
    );
    addTearDown(beat.dispose);

    await answered.future.timeout(const Duration(seconds: 2));
    expect(calls, greaterThanOrEqualTo(2));
  });
}
