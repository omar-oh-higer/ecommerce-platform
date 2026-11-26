import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shop_core/shop_core.dart';
import 'package:shop_dashboard/features/servers/load_balancing_cubit.dart';

/// Fake load balancer: rotates over 3 replicas. With [failNext] the next request gets
/// 502 Bad Gateway (nginx found no replica able to answer).
class FakeCluster implements HttpClientAdapter {
  int calls = 0;
  bool failNext = false;

  @override
  Future<ResponseBody> fetch(RequestOptions o, Stream<Uint8List>? s, Future<void>? c) async {
    calls++;
    if (failNext) {
      failNext = false;
      return ResponseBody.fromString('Bad Gateway', 502);
    }
    final replica = 'core-api-${(calls - 1) % 3 + 1}';
    return ResponseBody.fromString(jsonEncode({'status': 'ok'}), 200, headers: {
      Headers.contentTypeHeader: ['application/json'],
      'x-served-by': [replica],
    });
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  late FakeCluster cluster;
  late LoadBalancingCubit cubit;

  setUp(() {
    cluster = FakeCluster();
    cubit = LoadBalancingCubit(ApiClient(
      config: const ApiConfig(baseUrl: 'http://x'),
      storage: InMemoryTokenStorage(),
      adapter: cluster,
    ));
  });

  tearDown(() => cubit.close());

  test('a burst counts the answers of each replica', () async {
    await cubit.burst(count: 9);

    expect(cubit.state.sent, 9);
    expect(cubit.state.failed, 0);
    expect(cubit.state.counts, {'core-api-1': 3, 'core-api-2': 3, 'core-api-3': 3});
    expect(cubit.state.recent, hasLength(9));
    expect(cubit.state.busy, isFalse);
  });

  test('a failure is counted and NOT hidden by the automatic retry', () async {
    cluster.failNext = true;
    await cubit.burst(count: 1, parallel: 1);

    expect(cubit.state.failed, 1);
    expect(cluster.calls, 1, reason: 'This page must show the server\'s real answer.');
    expect(cubit.state.recent.single.ok, isFalse);
  });

  test('reset clears the counters', () async {
    await cubit.burst(count: 3);
    cubit.reset();
    expect(cubit.state.sent, 0);
    expect(cubit.state.counts, isEmpty);
  });
}
