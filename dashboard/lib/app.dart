import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:go_router/go_router.dart';
import 'package:shop_core/shop_core.dart';

import 'features/auth/login_page.dart';
import 'features/categories/categories_page.dart';
import 'features/servers/load_balancing_cubit.dart';
import 'features/servers/load_balancing_page.dart';
import 'features/notifications/notifications_page.dart';
import 'features/orders/order_detail_page.dart';
import 'features/orders/orders_cubit.dart';
import 'features/orders/orders_page.dart';
import 'features/products/product_form_page.dart';
import 'features/products/products_cubit.dart';
import 'features/products/products_page.dart';
import 'features/shell/admin_shell.dart';

class DashboardApp extends StatefulWidget {
  const DashboardApp({
    super.key,
    required this.auth,
    required this.api,
    required this.config,
    required this.catalog,
    required this.orders,
    required this.notifications,
    required this.unread,
    required this.realtime,
  });

  final AuthCubit auth;
  final ApiClient api;
  final ApiConfig config;
  final CatalogRepository catalog;
  final OrdersRepository orders;
  final NotificationsRepository notifications;
  final UnreadCountCubit unread;
  final RealtimeClient realtime;

  @override
  State<DashboardApp> createState() => _DashboardAppState();
}

class _DashboardAppState extends State<DashboardApp> with WidgetsBindingObserver {
  late final GoRouter _router = _buildRouter(widget.auth);
  late final StreamSubscription<AuthState> _sub;
  // Lists live as long as the signed-in session.
  late OrdersCubit _orders = OrdersCubit(widget.orders);
  late ProductsCubit _products = ProductsCubit(widget.catalog);

  // Requirement 4: the admin channel. Shows snack bars from anywhere in the app.
  final _messenger = GlobalKey<ScaffoldMessengerState>();
  StreamSubscription<RealtimeEvent>? _adminEvents;
  StreamSubscription<RealtimeStatus>? _connection;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _sub = widget.auth.stream.listen(_onAuth);
    _onAuth(widget.auth.state);
  }

  void _onAuth(AuthState s) {
    if (s is Authenticated) {
      widget.unread.start();
      _orders.load();
      _products.load();
      _startLive();
    } else if (s is Unauthenticated) {
      // Drop the previous admin's data.
      _stopLive();
      widget.unread.reset();
      _orders.close();
      _products.close();
      setState(() {
        _orders = OrdersCubit(widget.orders);
        _products = ProductsCubit(widget.catalog);
      });
    }
  }

  /// Join "private-admin.orders". The backend signs it only for administrators.
  void _startLive() {
    if (_adminEvents != null) return;
    widget.realtime.start();
    _adminEvents = widget.realtime.channel('private-admin.orders').listen(_onAdminEvent, onError: (Object _) {});
    // Back online after a gap: reload, events may have been missed meanwhile.
    _connection = widget.realtime.statusChanges
        .where((s) => s == RealtimeStatus.connected)
        .skip(1)
        .listen((_) => _orders.refresh());
  }

  void _stopLive() {
    _adminEvents?.cancel();
    _connection?.cancel();
    _adminEvents = null;
    _connection = null;
    widget.realtime.stop();
  }

  void _onAdminEvent(RealtimeEvent e) {
    // Any change to any order: the table and the per-status counters are reloaded at once.
    _orders.refresh();
    if (e.name != 'order.placed') return;

    final id = e.data['id'];
    final customer = (e.data['customer'] as Map?)?['name'] ?? 'a customer';
    // A new order should also make the bell badge go up.
    Future<void>.delayed(const Duration(seconds: 2), widget.unread.refresh);
    _messenger.currentState?.showSnackBar(SnackBar(
      content: Text('New order #$id from $customer · ${e.data['total']}'),
      duration: const Duration(seconds: 6),
      action: SnackBarAction(label: 'View', onPressed: () => _router.go('/orders/$id')),
    ));
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (widget.auth.state is! Authenticated) return;
    if (state == AppLifecycleState.resumed) {
      widget.unread.start();
    } else if (state == AppLifecycleState.hidden || state == AppLifecycleState.paused) {
      widget.unread.stop();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _sub.cancel();
    _stopLive();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => MultiRepositoryProvider(
        providers: [
          RepositoryProvider.value(value: widget.api),
          RepositoryProvider.value(value: widget.config),
          RepositoryProvider.value(value: widget.catalog),
          RepositoryProvider.value(value: widget.orders),
          RepositoryProvider.value(value: widget.notifications),
          RepositoryProvider.value(value: widget.realtime),
        ],
        child: MultiBlocProvider(
          providers: [
            BlocProvider.value(value: widget.auth),
            BlocProvider.value(value: widget.unread),
            BlocProvider<OrdersCubit>.value(value: _orders),
            BlocProvider<ProductsCubit>.value(value: _products),
            BlocProvider(create: (c) => NotificationsCubit(c.read<NotificationsRepository>())),
          ],
          child: MaterialApp.router(
            title: 'Shop administration',
            scaffoldMessengerKey: _messenger,
            debugShowCheckedModeBanner: false,
            theme: ThemeData(colorSchemeSeed: const Color(0xFF1B2433), useMaterial3: true),
            routerConfig: _router,
          ),
        ),
      );
}

/// Only an administrator ever reaches the shell. (The server is the real
/// authority: a customer token gets 403 on every admin call anyway.)
GoRouter _buildRouter(AuthCubit auth) => GoRouter(
      initialLocation: '/orders',
      refreshListenable: _StreamListenable(auth.stream),
      redirect: (context, state) {
        final s = auth.state;
        final loc = state.matchedLocation;
        if (s is AuthUnknown) return loc == '/splash' ? null : '/splash';
        if (s is Authenticated) return (loc == '/login' || loc == '/splash') ? '/orders' : null;
        return loc == '/login' ? null : '/login';
      },
      routes: [
        GoRoute(path: '/splash', builder: (_, _) => const Scaffold(body: Center(child: CircularProgressIndicator()))),
        GoRoute(path: '/login', builder: (_, _) => const LoginPage()),
        ShellRoute(
          builder: (_, _, child) => AdminShell(child: child),
          routes: [
            GoRoute(path: '/orders', builder: (_, _) => const OrdersPage(), routes: [
              GoRoute(
                path: ':id',
                builder: (_, state) => OrderDetailPage(
                    key: ValueKey(state.pathParameters['id']), orderId: int.parse(state.pathParameters['id']!)),
              ),
            ]),
            GoRoute(path: '/products', builder: (_, _) => const ProductsPage(), routes: [
              GoRoute(path: 'new', builder: (_, _) => const ProductFormPage()),
            ]),
            GoRoute(path: '/categories', builder: (_, _) => const CategoriesPage()),
            GoRoute(path: '/notifications', builder: (_, _) => const NotificationsPage()),
            // Requirement 5: watch the requests being shared by the 3 backend replicas.
            GoRoute(
              path: '/servers',
              builder: (context, _) => BlocProvider(
                create: (_) => LoadBalancingCubit(context.read<ApiClient>()),
                child: const LoadBalancingPage(),
              ),
            ),
          ],
        ),
      ],
    );

class _StreamListenable extends ChangeNotifier {
  _StreamListenable(Stream<dynamic> stream) {
    _sub = stream.listen((_) => notifyListeners());
  }
  late final StreamSubscription<dynamic> _sub;

  @override
  void dispose() {
    _sub.cancel();
    super.dispose();
  }
}
