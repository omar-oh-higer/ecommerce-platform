import 'package:flutter/material.dart';

import 'realtime_client.dart';

/// Small "● Live" / "○ Offline" label: shows whether the screen updates by itself.
class LiveIndicator extends StatelessWidget {
  const LiveIndicator(this.client, {super.key});
  final RealtimeClient client;

  @override
  Widget build(BuildContext context) => StreamBuilder<RealtimeStatus>(
        stream: client.statusChanges,
        initialData: client.status,
        builder: (context, snap) {
          final (color, label) = switch (snap.data ?? RealtimeStatus.disconnected) {
            RealtimeStatus.connected => (Colors.green, 'Live'),
            RealtimeStatus.connecting => (Colors.orange, 'Connecting'),
            RealtimeStatus.disconnected => (Colors.grey, 'Offline'),
          };
          return Tooltip(
            message: label == 'Live'
                ? 'Updates appear automatically'
                : 'Live updates paused: pull to refresh',
            child: Row(mainAxisSize: MainAxisSize.min, children: [
              Icon(Icons.circle, size: 10, color: color),
              const SizedBox(width: 4),
              Text(label, style: Theme.of(context).textTheme.labelMedium),
              const SizedBox(width: 8),
            ]),
          );
        },
      );
}
