import 'dart:async';
import 'dart:convert';

import 'package:equatable/equatable.dart';
import 'package:web_socket_channel/web_socket_channel.dart';

import '../errors/app_failure.dart';
import '../network/api_client.dart';

/// Connection state, for the "Live" indicator and for reloading after a gap.
enum RealtimeStatus { disconnected, connecting, connected }

/// One live event, e.g. `order.status_changed` on `private-orders.5`.
class RealtimeEvent extends Equatable {
  const RealtimeEvent({required this.channel, required this.name, required this.data});
  final String channel;
  final String name;
  final Map<String, dynamic> data;

  @override
  List<Object?> get props => [channel, name, data];
}

/// The minimum a WebSocket must do. The real one wraps `web_socket_channel`;
/// tests pass a fake, so the protocol is tested without a server.
abstract class RealtimeSocket {
  Stream<dynamic> get messages;
  void send(String text);
  Future<void> close();
}

typedef RealtimeConnector = RealtimeSocket Function(Uri uri);

class _WebSocket implements RealtimeSocket {
  _WebSocket(Uri uri) : _channel = WebSocketChannel.connect(uri) {
    // A failed connection is also reported on the stream (→ reconnect); ignore it here
    // so it is not reported a second time as an "unhandled error".
    _channel.ready.ignore();
  }
  final WebSocketChannel _channel;

  @override
  Stream<dynamic> get messages => _channel.stream;
  @override
  void send(String text) => _channel.sink.add(text);
  @override
  Future<void> close() async => _channel.sink.close();
}

/// Live updates over ONE WebSocket to the backend's Reverb server (Pusher protocol 7).
///
/// How a private channel is joined:
///  1. open `ws://host/app/<key>`; the server answers `pusher:connection_established`
///     with a `socket_id` that identifies this connection;
///  2. ask OUR backend `POST /broadcasting/auth {socket_id, channel_name}` with the JWT.
///     The backend checks who we are and whether we may hear that channel, and if so
///     returns a signature (`403` otherwise);
///  3. send `pusher:subscribe` with that signature. The server verifies it and from then
///     on forwards that channel's events to us.
///
/// Usage: `client.channel('private-orders.5').listen(...)`. The subscription is made when
/// the first listener arrives and removed when the last one cancels. After a dropped
/// connection the client reconnects by itself (1 s, 2 s, 4 s ... up to 30 s) and joins the
/// channels again; listen to [statusChanges] to reload data missed while offline.
class RealtimeClient {
  RealtimeClient({required this.api, RealtimeConnector? connector})
      : _connector = connector ?? _WebSocket.new;

  final ApiClient api;
  final RealtimeConnector _connector;

  final _statusController = StreamController<RealtimeStatus>.broadcast();
  final Map<String, StreamController<RealtimeEvent>> _channels = {};

  RealtimeSocket? _socket;
  StreamSubscription<dynamic>? _socketSub;
  String? _socketId;
  Uri? _uri;
  bool _running = false;
  Timer? _retryTimer;
  int _failures = 0;
  RealtimeStatus _status = RealtimeStatus.disconnected;

  RealtimeStatus get status => _status;
  Stream<RealtimeStatus> get statusChanges => _statusController.stream;

  /// Connect (call when the user signs in / the app comes back).
  Future<void> start() async {
    if (_running) return;
    _running = true;
    await _connect();
  }

  /// Disconnect and stay disconnected (sign out / app in background).
  /// Channels that still have listeners are joined again on the next [start].
  Future<void> stop() async {
    _running = false;
    _retryTimer?.cancel();
    await _dropSocket();
    _setStatus(RealtimeStatus.disconnected);
  }

  /// Events of one private channel, e.g. `private-orders.5` or `private-admin.orders`.
  /// A refused subscription (403) arrives as an [AppFailure] error on this stream.
  Stream<RealtimeEvent> channel(String name) {
    return _channels.putIfAbsent(name, () {
      late final StreamController<RealtimeEvent> controller;
      controller = StreamController<RealtimeEvent>.broadcast(
        onListen: () => _subscribe(name),
        onCancel: () {
          _channels.remove(name);
          _send('pusher:unsubscribe', {'channel': name});
          controller.close();
        },
      );
      return controller;
    }).stream;
  }

  Future<void> dispose() async {
    await stop();
    // Copy first: closing a channel removes it from the map (onCancel).
    final open = [..._channels.values];
    _channels.clear();
    for (final c in open) {
      await c.close();
    }
    await _statusController.close();
  }

  // ---- connection -------------------------------------------------------------------

  Future<void> _connect() async {
    if (!_running) return;
    _setStatus(RealtimeStatus.connecting);
    try {
      _uri ??= await _loadUri();
      if (!_running) return;
      final socket = _connector(_uri!);
      _socket = socket;
      _socketSub = socket.messages.listen(
        _onMessage,
        onError: (Object _) => _onClosed(),
        onDone: _onClosed,
        cancelOnError: true,
      );
    } catch (_) {
      _onClosed();
    }
  }

  /// `GET /realtime` gives the public key and path; the host is the API's own host.
  Future<Uri> _loadUri() async {
    final json = await api.getJson('/realtime');
    final data = (json['data'] as Map).cast<String, dynamic>();
    final base = Uri.parse(api.config.baseUrl);
    return base.replace(
      scheme: base.scheme == 'https' ? 'wss' : 'ws',
      path: data['path'] as String,
      queryParameters: {'protocol': '7', 'client': 'dart', 'version': '1.0'},
    );
  }

  void _onClosed() {
    _socketSub?.cancel();
    _socketSub = null;
    _socket = null;
    _socketId = null;
    if (!_running) return;
    _setStatus(RealtimeStatus.disconnected);
    // Exponential back-off so a down server is not hammered.
    final seconds = [1, 2, 4, 8, 16, 30][_failures.clamp(0, 5)];
    _failures++;
    _retryTimer?.cancel();
    _retryTimer = Timer(Duration(seconds: seconds), _connect);
  }

  Future<void> _dropSocket() async {
    await _socketSub?.cancel();
    _socketSub = null;
    final s = _socket;
    _socket = null;
    _socketId = null;
    await s?.close();
  }

  // ---- protocol ---------------------------------------------------------------------

  void _onMessage(dynamic raw) {
    final Map<String, dynamic> msg;
    try {
      msg = (jsonDecode(raw as String) as Map).cast<String, dynamic>();
    } catch (_) {
      return; // not a protocol message: ignore it
    }
    final event = msg['event'] as String? ?? '';
    final data = _decodeData(msg['data']);

    switch (event) {
      case 'pusher:connection_established':
        _socketId = data['socket_id'] as String?;
        _failures = 0;
        _setStatus(RealtimeStatus.connected);
        // (Re)join every channel someone is listening to.
        for (final name in _channels.keys) {
          _subscribe(name);
        }
      case 'pusher:ping':
        // The server checks we are alive; no pong = it closes the connection.
        _send('pusher:pong', {});
      case 'pusher:error' || 'pusher_internal:subscription_succeeded' || 'pusher:pong':
        break;
      default:
        final channel = msg['channel'] as String?;
        final controller = channel == null ? null : _channels[channel];
        if (controller != null && !controller.isClosed) {
          controller.add(RealtimeEvent(channel: channel!, name: event, data: data));
        }
    }
  }

  /// Ask the backend for a signature, then subscribe with it.
  Future<void> _subscribe(String name) async {
    final socketId = _socketId;
    if (socketId == null) return; // done on connection_established
    try {
      final json = await api.postJson('/broadcasting/auth', body: {
        'socket_id': socketId,
        'channel_name': name,
      });
      // The connection may have changed while we waited: that signature is for the old one.
      if (socketId != _socketId || !_channels.containsKey(name)) return;
      _send('pusher:subscribe', {'channel': name, 'auth': json['auth']});
    } on AppFailure catch (f) {
      final controller = _channels[name];
      if (controller != null && !controller.isClosed) controller.addError(f);
    }
  }

  void _send(String event, Map<String, dynamic> data) {
    _socket?.send(jsonEncode({'event': event, 'data': data}));
  }

  /// Pusher sends `data` as a JSON *string* inside the JSON message.
  static Map<String, dynamic> _decodeData(Object? data) {
    if (data is Map) return data.cast<String, dynamic>();
    if (data is String && data.isNotEmpty) {
      try {
        final decoded = jsonDecode(data);
        if (decoded is Map) return decoded.cast<String, dynamic>();
      } catch (_) {}
    }
    return const {};
  }

  void _setStatus(RealtimeStatus s) {
    if (_status == s) return;
    _status = s;
    if (!_statusController.isClosed) _statusController.add(s);
  }
}
