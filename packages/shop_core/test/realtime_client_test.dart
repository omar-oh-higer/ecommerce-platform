import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shop_core/shop_core.dart';

/// Fake backend: `/realtime` gives the key, `/broadcasting/auth` signs only the
/// channels in [allowed] (403 otherwise, like routes/channels.php).
class FakeBackend implements HttpClientAdapter {
  final allowed = <String>{'private-orders.5'};
  final authRequests = <Map<String, dynamic>>[];

  @override
  Future<ResponseBody> fetch(RequestOptions o, Stream<Uint8List>? s, Future<void>? c) async {
    ResponseBody json(int code, Object body) => ResponseBody.fromString(jsonEncode(body), code,
        headers: {Headers.contentTypeHeader: ['application/json']});
    if (o.path.endsWith('/realtime')) {
      return json(200, {'data': {'key': 'shop-key', 'path': '/app/shop-key'}});
    }
    if (o.path.endsWith('/broadcasting/auth')) {
      final body = (o.data as Map).cast<String, dynamic>();
      authRequests.add(body);
      if (!allowed.contains(body['channel_name'])) {
        return json(403, {'error': {'code': 'FORBIDDEN', 'message': 'Forbidden', 'details': {}}});
      }
      return json(200, {'auth': 'shop-key:sig-${body['socket_id']}'});
    }
    return json(404, {});
  }

  @override
  void close({bool force = false}) {}
}

/// Fake WebSocket: the test plays the server.
class FakeSocket implements RealtimeSocket {
  FakeSocket(this.uri);
  final Uri uri;
  final incoming = StreamController<dynamic>();
  final sent = <Map<String, dynamic>>[];
  bool closed = false;

  @override
  Stream<dynamic> get messages => incoming.stream;
  @override
  void send(String text) => sent.add((jsonDecode(text) as Map).cast<String, dynamic>());
  @override
  Future<void> close() async => closed = true;

  void serverSends(String event, {String? channel, Object? data}) => incoming.add(jsonEncode({
        'event': event,
        'channel': ?channel,
        // Pusher puts data as a JSON string inside the message.
        'data': jsonEncode(data ?? {}),
      }));

  Iterable<Map<String, dynamic>> sentEvents(String event) => sent.where((m) => m['event'] == event);
}

void main() {
  late FakeBackend backend;
  late List<FakeSocket> sockets;
  late RealtimeClient client;

  Future<void> settle() => Future<void>.delayed(const Duration(milliseconds: 50));

  setUp(() async {
    backend = FakeBackend();
    sockets = [];
    final storage = InMemoryTokenStorage();
    await storage.write('jwt');
    client = RealtimeClient(
      api: ApiClient(config: const ApiConfig(baseUrl: 'http://shop.test:8000'), storage: storage, adapter: backend),
      connector: (uri) {
        final s = FakeSocket(uri);
        sockets.add(s);
        return s;
      },
    );
  });

  tearDown(() => client.dispose());

  Future<FakeSocket> connect() async {
    await client.start();
    await settle();
    sockets.last.serverSends('pusher:connection_established', data: {'socket_id': '11.22'});
    await settle();
    return sockets.last;
  }

  test('connects to the Reverb path given by the backend', () async {
    final socket = await connect();
    expect(socket.uri.toString(), 'ws://shop.test:8000/app/shop-key?protocol=7&client=dart&version=1.0');
    expect(client.status, RealtimeStatus.connected);
  });

  test('a channel is joined with the signature from the backend and delivers its events', () async {
    final socket = await connect();
    final events = <RealtimeEvent>[];
    final sub = client.channel('private-orders.5').listen(events.add);
    await settle();

    expect(backend.authRequests.single, {'socket_id': '11.22', 'channel_name': 'private-orders.5'});
    expect(socket.sentEvents('pusher:subscribe').single['data'],
        {'channel': 'private-orders.5', 'auth': 'shop-key:sig-11.22'});

    socket.serverSends('order.status_changed', channel: 'private-orders.5', data: {'id': 5, 'status': 'confirmed'});
    socket.serverSends('order.status_changed', channel: 'private-orders.6', data: {'id': 6}); // not ours
    await settle();

    expect(events, [
      const RealtimeEvent(
          channel: 'private-orders.5', name: 'order.status_changed', data: {'id': 5, 'status': 'confirmed'}),
    ]);

    await sub.cancel();
    expect(socket.sentEvents('pusher:unsubscribe').single['data'], {'channel': 'private-orders.5'});
  });

  test('a refused channel (403) is reported and never subscribed', () async {
    final socket = await connect();
    Object? error;
    client.channel('private-admin.orders').listen((_) {}, onError: (Object e) => error = e);
    await settle();

    expect(error, isA<ForbiddenFailure>());
    expect(socket.sentEvents('pusher:subscribe'), isEmpty);
  });

  test('answers the server ping so the connection is kept', () async {
    final socket = await connect();
    socket.serverSends('pusher:ping');
    await settle();
    expect(socket.sentEvents('pusher:pong'), hasLength(1));
  });

  test('after a dropped connection it reconnects and joins the channels again', () async {
    final first = await connect();
    final statuses = <RealtimeStatus>[];
    client.statusChanges.listen(statuses.add);
    client.channel('private-orders.5').listen((_) {});
    await settle();

    await first.incoming.close(); // server went away
    await settle();
    expect(client.status, RealtimeStatus.disconnected);

    await Future<void>.delayed(const Duration(milliseconds: 1100)); // first retry after 1 s
    final second = sockets.last;
    expect(second, isNot(same(first)));
    second.serverSends('pusher:connection_established', data: {'socket_id': '33.44'});
    await settle();

    expect(second.sentEvents('pusher:subscribe').single['data'],
        {'channel': 'private-orders.5', 'auth': 'shop-key:sig-33.44'});
    expect(statuses, containsAllInOrder([RealtimeStatus.disconnected, RealtimeStatus.connected]));
  });

  test('stop closes the socket and does not reconnect', () async {
    final socket = await connect();
    await client.stop();
    expect(socket.closed, isTrue);
    expect(client.status, RealtimeStatus.disconnected);
    await Future<void>.delayed(const Duration(milliseconds: 1100));
    expect(sockets, hasLength(1));
  });
}
