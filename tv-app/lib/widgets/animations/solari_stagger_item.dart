import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/widgets.dart';

/// Staggered entrance animation widget for TV rows and cards.
///
/// Uses only [Transform.translate] and [Opacity] (no blur shaders) and
/// respects [MediaQuery.disableAnimationsOf].
class SolariStaggerItem extends StatefulWidget {
  const SolariStaggerItem({
    super.key,
    required this.index,
    required this.child,
    this.duration = const Duration(milliseconds: 320),
    this.staggerStep = const Duration(milliseconds: 45),
    this.maxStaggerIndex = 12,
    this.offsetY = 14.0,
    this.curve = Curves.easeOutCubic,
  });

  final int index;
  final Widget child;
  final Duration duration;
  final Duration staggerStep;
  final int maxStaggerIndex;
  final double offsetY;
  final Curve curve;

  @override
  State<SolariStaggerItem> createState() => _SolariStaggerItemState();
}

class _SolariStaggerItemState extends State<SolariStaggerItem>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;
  late Animation<double> _curved;
  Timer? _delayTimer;
  bool _started = false;

  @override
  void initState() {
    super.initState();
    _controller = AnimationController(
      vsync: this,
      duration: widget.duration,
    );
    _curved = CurvedAnimation(parent: _controller, curve: widget.curve);
  }

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    if (_started) {
      return;
    }
    _started = true;

    if (MediaQuery.disableAnimationsOf(context)) {
      _controller.value = 1.0;
      return;
    }

    final clampedIndex = math.min(math.max(widget.index, 0), widget.maxStaggerIndex);
    final delay = widget.staggerStep * clampedIndex;
    if (delay == Duration.zero) {
      _controller.forward();
    } else {
      _delayTimer = Timer(delay, () {
        if (mounted) {
          _controller.forward();
        }
      });
    }
  }

  @override
  void didUpdateWidget(covariant SolariStaggerItem oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.duration != widget.duration) {
      _controller.duration = widget.duration;
    }
    if (oldWidget.curve != widget.curve) {
      _curved = CurvedAnimation(parent: _controller, curve: widget.curve);
    }
  }

  @override
  void dispose() {
    _delayTimer?.cancel();
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    if (MediaQuery.disableAnimationsOf(context)) {
      return widget.child;
    }

    return AnimatedBuilder(
      animation: _curved,
      child: widget.child,
      builder: (context, child) {
        final t = _curved.value;
        return Opacity(
          opacity: t.clamp(0.0, 1.0),
          child: Transform.translate(
            offset: Offset(0.0, (1.0 - t) * widget.offsetY),
            child: child,
          ),
        );
      },
    );
  }
}
