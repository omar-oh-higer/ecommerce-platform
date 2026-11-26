import 'dart:async';

import 'package:dio/dio.dart';
import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:shop_core/shop_core.dart';

/// One request sent by this page: who answered it, or that it failed.
class Probe extends Equatable {
  const Probe({required this.at, this.replica, this.status, this.error});
  final DateTime at;
  final String? replica;
  final int? status;
  final String? error;

  bool get ok => status == 200;

  @override
  List<Object?> get props => [at, replica, status, error];
}

class LoadBalancingState extends Equatable {
  const LoadBalancingState({
    this.counts = const {},
    this.sent = 0,
    this.failed = 0,
    this.live = false,
    this.busy = false,
    this.recent = const [],
  });

  /// Answers per replica name.
  final Map<String, int> counts;
  final int sent;
  final int failed;

  /// Live traffic: one request every [LoadBalancingCubit.liveInterval].
  final bool live;

  /// A burst is being sent.
  final bool busy;

  /// The last requests, newest first (for the strip of coloured dots).
  final List<Probe> recent;

  LoadBalancingState copyWith({
    Map<String, int>? counts,
    int? sent,
    int? failed,
    bool? live,
    bool? busy,
    List<Probe>? recent,
  }) =>
      LoadBalancingState(
        counts: counts ?? this.counts,
        sent: sent ?? this.sent,
        failed: failed ?? this.failed,
        live: live ?? this.live,
        busy: busy ?? this.busy,
        recent: recent ?? this.recent,
      );

  @override
  List<Object?> get props => [counts, sent, failed, live, busy, recent];
}

/// Sends small requests (`GET /api/v1`, the status endpoint) and counts which of the
/// 3 backend replicas answered each one (`X-Served-By`), to SEE the load balancing.
///
/// Requests are sent WITHOUT the app's automatic retry, so a failure shows here exactly
/// as the server produced it: stopping a replica should give 0 failures because nginx
/// moves the requests to the other two, not because the app hides errors.
class LoadBalancingCubit extends Cubit<LoadBalancingState> {
  LoadBalancingCubit(this._api) : super(const LoadBalancingState());

  final ApiClient _api;
  Timer? _timer;

  /// ~85 requests per minute: below the API's limit of 120 per minute per user.
  static const liveInterval = Duration(milliseconds: 700);
  static const recentSize = 60;

  /// Send [count] requests, [parallel] at a time.
  ///
  /// One at a time by default: each request then finds all 3 replicas idle, and least_conn
  /// shares equally-idle replicas in turn, so the screen shows the sharing clearly (10/10/10).
  /// With several in flight at once, which replica is free a few milliseconds earlier decides,
  /// and 30 tiny requests do not split evenly. The behaviour under real parallel load is what
  /// the load test proves (scripts/loadtest.sh: 500 requests → 167/167/167).
  Future<void> burst({int count = 30, int parallel = 1}) async {
    if (state.busy) return;
    emit(state.copyWith(busy: true));
    for (var i = 0; i < count; i += parallel) {
      final n = (count - i) < parallel ? count - i : parallel;
      await Future.wait([for (var j = 0; j < n; j++) _probe()]);
      if (isClosed) return;
    }
    emit(state.copyWith(busy: false));
  }

  void toggleLive() {
    if (state.live) {
      _timer?.cancel();
      emit(state.copyWith(live: false));
    } else {
      _timer = Timer.periodic(liveInterval, (_) => _probe());
      emit(state.copyWith(live: true));
    }
  }

  void reset() => emit(LoadBalancingState(live: state.live, busy: state.busy));

  Future<void> _probe() async {
    Probe probe;
    try {
      final res = await _api.dio.get<dynamic>('/', options: GatewayRetryInterceptor.noRetry());
      probe = Probe(at: DateTime.now(), replica: res.headers.value('x-served-by'), status: res.statusCode);
    } on DioException catch (e) {
      probe = Probe(
        at: DateTime.now(),
        replica: e.response?.headers.value('x-served-by'),
        status: e.response?.statusCode,
        error: e.response == null ? 'no response' : 'HTTP ${e.response!.statusCode}',
      );
    }
    if (isClosed) return;

    final counts = Map<String, int>.of(state.counts);
    if (probe.ok && probe.replica != null) {
      counts[probe.replica!] = (counts[probe.replica!] ?? 0) + 1;
    }
    emit(state.copyWith(
      counts: counts,
      sent: state.sent + 1,
      failed: state.failed + (probe.ok ? 0 : 1),
      recent: [probe, ...state.recent].take(recentSize).toList(),
    ));
  }

  @override
  Future<void> close() {
    _timer?.cancel();
    return super.close();
  }
}
