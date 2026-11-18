import 'dart:async';

import '../../core/app_back_button.dart';
import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:shop_core/shop_core.dart';

import '../catalog/product_widgets.dart';
import 'order_widgets.dart';

class OrderDetailPage extends StatefulWidget {
  const OrderDetailPage({super.key, required this.orderId});
  final int orderId;
  @override
  State<OrderDetailPage> createState() => _OrderDetailPageState();
}

class _OrderDetailPageState extends State<OrderDetailPage> {
  Order? _order;
  AppFailure? _failure;

  // Live tracking (requirement 4): this order's private channel. The backend only signs the
  // subscription for the order's owner, so nobody else can follow this order.
  StreamSubscription<RealtimeEvent>? _live;
  StreamSubscription<RealtimeStatus>? _connection;

  @override
  void initState() {
    super.initState();
    _load();

    final realtime = context.read<RealtimeClient>();
    _live = realtime.channel('private-orders.${widget.orderId}').listen(
      _onLiveEvent,
      // Refused or failed: the page still works, just without live updates.
      onError: (Object _) {},
    );
    // Back online after a gap (no network, app was in the background): we may have missed
    // an event, so read the order again.
    _connection = realtime.statusChanges
        .where((s) => s == RealtimeStatus.connected)
        .skip(1)
        .listen((_) => _load());
  }

  void _onLiveEvent(RealtimeEvent e) {
    if (e.name != 'order.status_changed') return;
    // The event says the status changed; the API stays the source of truth for the details.
    _load();
    final status = OrderStatus.parse(e.data['status']);
    ScaffoldMessenger.maybeOf(context)?.showSnackBar(
      SnackBar(content: Text('Order #${widget.orderId} is now ${status.label.toLowerCase()}')),
    );
  }

  @override
  void dispose() {
    _live?.cancel(); // last listener gone → unsubscribes from the channel
    _connection?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _failure = null);
    try {
      final o = await context.read<OrdersRepository>().get(widget.orderId);
      if (mounted) setState(() => _order = o);
    } on AppFailure catch (f) {
      if (mounted) setState(() => _failure = f);
    }
  }

  @override
  Widget build(BuildContext context) {
    final o = _order;
    return Scaffold(
      appBar: AppBar(
        leading: const AppBackButton(fallback: '/orders'),
        title: Text('Order #${widget.orderId}'),
        actions: [LiveIndicator(context.read<RealtimeClient>())],
      ),
      body: switch ((o, _failure)) {
        (null, null) => const Center(child: CircularProgressIndicator()),
        (null, final f?) => ErrorView(f, onRetry: _load),
        (final o?, _) => RefreshIndicator(
          onRefresh: _load,
          child: ListView(
            physics: const AlwaysScrollableScrollPhysics(),
            padding: const EdgeInsets.all(16),
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [StatusChip(o.status), Text(formatDate(o.createdAt))],
              ),
              const SizedBox(height: 16),
              StatusTimeline(o.status, stockReturnPending: o.stockReturnPending),
              const Divider(height: 32),
              for (final i in o.items)
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(i.name),
                  subtitle: Text('${i.quantity} × ${i.unitPrice}'),
                  trailing: Text(i.lineTotal.toString()),
                ),
              const Divider(),
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Text('Total', style: Theme.of(context).textTheme.titleMedium),
                  Text(
                    o.total.toString(),
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                ],
              ),
            ],
          ),
        ),
      },
    );
  }
}
