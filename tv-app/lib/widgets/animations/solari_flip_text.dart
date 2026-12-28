import 'dart:math' as math;

import 'package:flutter/widgets.dart';

/// Solari split-flap inspired text transition widget.
///
/// Uses only [Transform] and [Opacity] (no blur shaders) and respects
/// [MediaQuery.disableAnimationsOf].
class SolariFlipText extends StatefulWidget {
  const SolariFlipText(
    this.text, {
    super.key,
    this.style,
    this.textAlign,
    this.maxLines,
    this.overflow,
    this.softWrap,
    this.duration = const Duration(milliseconds: 360),
    this.tabularFigures = true,
  });

  final String text;
  final TextStyle? style;
  final TextAlign? textAlign;
  final int? maxLines;
  final TextOverflow? overflow;
  final bool? softWrap;
  final Duration duration;
  final bool tabularFigures;

  @override
  State<SolariFlipText> createState() => _SolariFlipTextState();
}

class _SolariFlipTextState extends State<SolariFlipText>
    with SingleTickerProviderStateMixin {
  late final AnimationController _controller;
  late String _currentText;
  String? _previousText;

  @override
  void initState() {
    super.initState();
    _currentText = widget.text;
    _controller = AnimationController(
      vsync: this,
      duration: widget.duration,
      value: 1.0,
    );
  }

  @override
  void didUpdateWidget(covariant SolariFlipText oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.duration != widget.duration) {
      _controller.duration = widget.duration;
    }
    if (oldWidget.text != widget.text) {
      final disableAnimations = MediaQuery.disableAnimationsOf(context);
      if (disableAnimations) {
        _previousText = null;
        _currentText = widget.text;
        _controller.value = 1.0;
      } else {
        _previousText = _currentText;
        _currentText = widget.text;
        _controller.forward(from: 0.0);
      }
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  TextStyle? _resolveStyle(BuildContext context) {
    final base = widget.style;
    if (!widget.tabularFigures) {
      return base;
    }
    final existingFeatures = base?.fontFeatures ?? const <FontFeature>[];
    final hasTabular = existingFeatures.any(
      (f) => f.feature == 'tnum' && f.value == 1,
    );
    if (hasTabular) {
      return base;
    }
    return (base ?? const TextStyle()).copyWith(
      fontFeatures: <FontFeature>[
        ...existingFeatures,
        const FontFeature.tabularFigures(),
      ],
    );
  }

  Widget _buildText(String value, TextStyle? style) {
    return Text(
      value,
      style: style,
      textAlign: widget.textAlign,
      maxLines: widget.maxLines,
      overflow: widget.overflow,
      softWrap: widget.softWrap,
    );
  }

  @override
  Widget build(BuildContext context) {
    final resolvedStyle = _resolveStyle(context);
    final disableAnimations = MediaQuery.disableAnimationsOf(context);

    if (disableAnimations || _previousText == null || _controller.isCompleted) {
      return _buildText(_currentText, resolvedStyle);
    }

    return AnimatedBuilder(
      animation: _controller,
      builder: (context, _) {
        final t = _controller.value;

        // Outgoing flap: 0.0 -> 0.5
        final outProgress = (t / 0.5).clamp(0.0, 1.0);
        final outCurve = Curves.easeInCubic.transform(outProgress);
        final outOpacity = (1.0 - outCurve).clamp(0.0, 1.0);
        final outAngle = outCurve * (math.pi / 2.6);
        final outDy = outCurve * 8.0;

        // Incoming flap: 0.35 -> 1.0
        final inProgress = ((t - 0.35) / 0.65).clamp(0.0, 1.0);
        final inCurve = Curves.easeOutCubic.transform(inProgress);
        final inOpacity = inCurve.clamp(0.0, 1.0);
        final inAngle = -(1.0 - inCurve) * (math.pi / 2.6);
        final inDy = -(1.0 - inCurve) * 8.0;

        return Stack(
          alignment: _alignmentForTextAlign(widget.textAlign),
          children: <Widget>[
            if (outOpacity > 0.01 && _previousText != null)
              Opacity(
                opacity: outOpacity,
                child: Transform(
                  alignment: Alignment.center,
                  transform: Matrix4.identity()
                    ..setEntry(3, 2, 0.0018)
                    ..translateByDouble(0.0, outDy, 0.0, 1.0)
                    ..rotateX(outAngle),
                  child: _buildText(_previousText!, resolvedStyle),
                ),
              ),
            Opacity(
              opacity: inOpacity,
              child: Transform(
                alignment: Alignment.center,
                transform: Matrix4.identity()
                  ..setEntry(3, 2, 0.0018)
                  ..translateByDouble(0.0, inDy, 0.0, 1.0)
                  ..rotateX(inAngle),
                child: _buildText(_currentText, resolvedStyle),
              ),
            ),
          ],
        );
      },
    );
  }

  Alignment _alignmentForTextAlign(TextAlign? align) {
    return switch (align) {
      TextAlign.center => Alignment.center,
      TextAlign.right || TextAlign.end => Alignment.centerRight,
      _ => Alignment.centerLeft,
    };
  }
}
