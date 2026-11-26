import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import 'load_balancing_cubit.dart';

/// Requirement 5, made visible: the backend runs as 3 replicas behind nginx.
/// This page sends requests and shows which replica answered each one.
///
/// Demo: turn on "Live traffic", then `docker compose stop core-api-2`:
/// its bar stops growing, the other two take over, and "Failed" stays at 0.
class LoadBalancingPage extends StatelessWidget {
  const LoadBalancingPage({super.key});

  static const replicas = ['core-api-1', 'core-api-2', 'core-api-3'];
  static const colors = [Colors.indigo, Colors.teal, Colors.orange];

  static Color colorOf(String? replica) {
    final i = replicas.indexOf(replica ?? '');
    return i < 0 ? Colors.grey : colors[i];
  }

  @override
  Widget build(BuildContext context) {
    final cubit = context.read<LoadBalancingCubit>();
    final text = Theme.of(context).textTheme;

    return BlocBuilder<LoadBalancingCubit, LoadBalancingState>(builder: (context, s) {
      final answered = s.counts.values.fold<int>(0, (a, b) => a + b);
      return ListView(padding: const EdgeInsets.all(24), children: [
        Text('Load balancing', style: text.headlineSmall),
        const SizedBox(height: 4),
        const Text('The API runs as 3 identical replicas behind nginx (strategy: least connections). '
            'Each request below is answered by one of them.'),
        const SizedBox(height: 16),
        Wrap(spacing: 12, runSpacing: 12, crossAxisAlignment: WrapCrossAlignment.center, children: [
          FilledButton.icon(
            onPressed: s.busy ? null : () => cubit.burst(),
            icon: const Icon(Icons.send),
            label: const Text('Send 30 requests'),
          ),
          FilterChip(
            selected: s.live,
            onSelected: (_) => cubit.toggleLive(),
            avatar: Icon(s.live ? Icons.pause : Icons.play_arrow, size: 18),
            label: Text(s.live ? 'Live traffic: on' : 'Live traffic: off'),
          ),
          TextButton.icon(onPressed: cubit.reset, icon: const Icon(Icons.restart_alt), label: const Text('Reset')),
          if (s.busy) const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(strokeWidth: 2)),
        ]),
        const SizedBox(height: 24),
        Wrap(spacing: 16, runSpacing: 16, children: [
          _Stat('Sent', '${s.sent}', null),
          _Stat('Failed', '${s.failed}', s.failed > 0 ? Colors.red : Colors.green),
        ]),
        const SizedBox(height: 24),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('Answered by', style: text.titleMedium),
              const SizedBox(height: 12),
              for (final r in replicas) _ReplicaBar(r, s.counts[r] ?? 0, answered, colorOf(r)),
            ]),
          ),
        ),
        const SizedBox(height: 16),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text('Last requests (newest first)', style: text.titleMedium),
              const SizedBox(height: 12),
              if (s.recent.isEmpty) const Text('No requests yet.'),
              Wrap(spacing: 4, runSpacing: 4, children: [
                for (final p in s.recent)
                  Tooltip(
                    message: p.ok
                        ? '${p.replica} · ${TimeOfDay.fromDateTime(p.at).format(context)}'
                        : 'FAILED: ${p.error ?? p.status}',
                    child: Container(
                      width: 14,
                      height: 14,
                      decoration: BoxDecoration(
                        color: p.ok ? colorOf(p.replica) : Colors.red,
                        shape: p.ok ? BoxShape.circle : BoxShape.rectangle,
                      ),
                    ),
                  ),
              ]),
              const SizedBox(height: 12),
              Wrap(spacing: 16, children: [
                for (final r in replicas) _Legend(r, colorOf(r)),
                const _Legend('failed', Colors.red),
              ]),
            ]),
          ),
        ),
      ]);
    });
  }
}

class _Stat extends StatelessWidget {
  const _Stat(this.label, this.value, this.color);
  final String label;
  final String value;
  final Color? color;

  @override
  Widget build(BuildContext context) => SizedBox(
        width: 150,
        child: Card(
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(label),
              Text(value, style: Theme.of(context).textTheme.headlineSmall?.copyWith(color: color)),
            ]),
          ),
        ),
      );
}

class _ReplicaBar extends StatelessWidget {
  const _ReplicaBar(this.name, this.count, this.total, this.color);
  final String name;
  final int count;
  final int total;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final share = total == 0 ? 0.0 : count / total;
    return Padding(
      padding: const EdgeInsets.only(bottom: 10),
      child: Row(children: [
        SizedBox(width: 100, child: Text(name)),
        Expanded(
          child: ClipRRect(
            borderRadius: BorderRadius.circular(4),
            child: LinearProgressIndicator(value: share, minHeight: 14, color: color, backgroundColor: color.withValues(alpha: .12)),
          ),
        ),
        SizedBox(width: 110, child: Text('  $count  (${(share * 100).toStringAsFixed(0)}%)')),
      ]),
    );
  }
}

class _Legend extends StatelessWidget {
  const _Legend(this.label, this.color);
  final String label;
  final Color color;

  @override
  Widget build(BuildContext context) => Row(mainAxisSize: MainAxisSize.min, children: [
        Container(width: 10, height: 10, color: color),
        const SizedBox(width: 4),
        Text(label, style: Theme.of(context).textTheme.labelSmall),
      ]);
}
