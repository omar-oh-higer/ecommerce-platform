import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';

/// Which backend replica answered the last request (requirement 5).
///
/// The backend runs as 3 copies behind a load balancer (nginx). Every response
/// carries `X-Served-By: core-api-1|2|3`. Screens can listen to [last] to show
/// it, which makes the load balancing visible in the app.
class ServedByTracker {
  /// Name of the replica that answered the most recent request (null before the first).
  final ValueNotifier<String?> last = ValueNotifier<String?>(null);

  void record(Headers headers) {
    final name = headers.value('x-served-by');
    if (name != null && name.isNotEmpty) last.value = name;
  }
}

/// Reads the header from every response, successful or not (a 404 was answered by a replica too).
class ServedByInterceptor extends Interceptor {
  ServedByInterceptor(this.tracker);
  final ServedByTracker tracker;

  @override
  void onResponse(Response<dynamic> response, ResponseInterceptorHandler handler) {
    tracker.record(response.headers);
    handler.next(response);
  }

  @override
  void onError(DioException err, ErrorInterceptorHandler handler) {
    final res = err.response;
    if (res != null) tracker.record(res.headers);
    handler.next(err);
  }
}
