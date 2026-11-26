import 'package:dio/dio.dart';

/// Retries a READ request once when the problem is between us and the backend,
/// not in the request itself (requirement 5: the system keeps working while a
/// replica or the load balancer restarts).
///
/// Retried, once, after a short pause:
///  - 502 Bad Gateway / 504 Gateway Timeout: the load balancer could not get an
///    answer from a replica (e.g. it was stopping at that instant);
///  - the connection itself failed or was cut.
///
/// Never retried:
///  - POST / PATCH / DELETE: the server may already have done it (placing an order
///    twice is worse than showing an error);
///  - 503 from our API: that is "inventory service unavailable", a real answer
///    shown to the user, not a gateway problem;
///  - any other status (4xx...): the request itself was refused.
class GatewayRetryInterceptor extends Interceptor {
  GatewayRetryInterceptor(this.dio, {this.delay = const Duration(milliseconds: 300)});

  final Dio dio;
  final Duration delay;

  static const _retriedKey = 'gateway_retried';
  static const _safeMethods = {'GET', 'HEAD'};

  /// Send a request WITHOUT this retry: used where we want to see exactly what the
  /// server answered (the dashboard's load-balancing page).
  static Options noRetry() => Options(extra: {_retriedKey: true});

  static bool shouldRetry(DioException err) {
    final req = err.requestOptions;
    if (!_safeMethods.contains(req.method.toUpperCase())) return false;
    if (req.extra[_retriedKey] == true) return false;
    final status = err.response?.statusCode;
    if (status == 502 || status == 504) return true;
    return err.response == null &&
        (err.type == DioExceptionType.connectionError ||
            err.type == DioExceptionType.connectionTimeout);
  }

  @override
  Future<void> onError(DioException err, ErrorInterceptorHandler handler) async {
    if (!shouldRetry(err)) return handler.next(err);

    await Future<void>.delayed(delay);
    final req = err.requestOptions..extra[_retriedKey] = true;
    try {
      handler.resolve(await dio.fetch<dynamic>(req));
    } on DioException catch (e) {
      handler.next(e);
    }
  }
}
