import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shop_core/shop_core.dart';

/// Fake load balancer: answers with the queued statuses in order, each from a "replica".
class FakeBalancer implements HttpClientAdapter {
  FakeBalancer(this.script);

  /// One entry per call: an HTTP status, or 0 for "connection failed".
  final List<int> script;
  final calls = <String>[];
  int _replica = 0;

  @override
  Future<ResponseBody> fetch(RequestOptions o, Stream<Uint8List>? s, Future<void>? c) async {
    calls.add('${o.method} ${o.path}');
    final status = script.isEmpty ? 200 : script.removeAt(0);
    if (status == 0) {
      throw DioException.connectionError(requestOptions: o, reason: 'Connection refused');
    }
    final replica = 'core-api-${(_replica++ % 3) + 1}';
    final body = status == 503
        ? {'error': {'code': 'INVENTORY_UNAVAILABLE', 'message': 'down', 'details': {}}}
        : {'ok': status == 200};
    return ResponseBody.fromString(jsonEncode(body), status, headers: {
      Headers.contentTypeHeader: ['application/json'],
      'x-served-by': [replica],
    });
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  ApiClient client(FakeBalancer server) => ApiClient(
        config: const ApiConfig(baseUrl: 'http://x'),
        storage: InMemoryTokenStorage(),
        adapter: server,
      );

  test('remembers which replica answered the last request', () async {
    final api = client(FakeBalancer([200, 200, 200]));
    expect(api.servedBy.last.value, isNull);

    await api.getJson('/products');
    expect(api.servedBy.last.value, 'core-api-1');
    await api.getJson('/products');
    await api.getJson('/products');
    expect(api.servedBy.last.value, 'core-api-3');
  });

  test('a read that gets 502 from the load balancer is retried once and succeeds', () async {
    final server = FakeBalancer([502, 200]);
    final res = await client(server).getJson('/products');

    expect(res['ok'], isTrue);
    expect(server.calls, ['GET /products', 'GET /products']);
  });

  test('a read whose connection failed is retried once', () async {
    final server = FakeBalancer([0, 200]);
    expect((await client(server).getJson('/products'))['ok'], isTrue);
    expect(server.calls, hasLength(2));
  });

  test('it is retried only ONCE: a second gateway error is reported', () async {
    final server = FakeBalancer([504, 504, 200]);
    await expectLater(client(server).getJson('/products'), throwsA(isA<AppFailure>()));
    expect(server.calls, hasLength(2));
  });

  test('an order (POST) is never sent twice', () async {
    final server = FakeBalancer([502, 200]);
    await expectLater(client(server).postJson('/orders', body: {}), throwsA(isA<AppFailure>()));
    expect(server.calls, ['POST /orders']);
  });

  test('503 "inventory unavailable" is a real answer, not retried', () async {
    final server = FakeBalancer([503, 200]);
    await expectLater(client(server).getJson('/products'), throwsA(isA<ServiceUnavailableFailure>()));
    expect(server.calls, hasLength(1));
  });
}
