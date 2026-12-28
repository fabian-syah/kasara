import 'package:flutter/widgets.dart';
import 'package:lottie/lottie.dart';

/// Lightweight Lottie wrapper tuned for Android TV hardware.
///
/// Forces 30fps and [RenderCache.drawingCommands], respects
/// [MediaQuery.disableAnimationsOf], and fails safely if an asset cannot load.
class TvLottieBadge extends StatelessWidget {
  const TvLottieBadge({
    super.key,
    required this.assetPath,
    this.width,
    this.height,
    this.color,
    this.repeat = true,
    this.animate = true,
    this.fit = BoxFit.contain,
  });

  factory TvLottieBadge.loading({
    Key? key,
    double width = 48,
    double height = 18,
    Color? color,
    bool repeat = true,
  }) {
    return TvLottieBadge(
      key: key,
      assetPath: 'assets/lottie/loading_dots.json',
      width: width,
      height: height,
      color: color,
      repeat: repeat,
    );
  }

  factory TvLottieBadge.empty({
    Key? key,
    double width = 72,
    double height = 72,
    Color? color,
    bool repeat = true,
  }) {
    return TvLottieBadge(
      key: key,
      assetPath: 'assets/lottie/empty_box.json',
      width: width,
      height: height,
      color: color,
      repeat: repeat,
    );
  }

  factory TvLottieBadge.livePulse({
    Key? key,
    double width = 20,
    double height = 20,
    Color? color,
    bool repeat = true,
  }) {
    return TvLottieBadge(
      key: key,
      assetPath: 'assets/lottie/live_pulse.json',
      width: width,
      height: height,
      color: color,
      repeat: repeat,
    );
  }

  final String assetPath;
  final double? width;
  final double? height;
  final Color? color;
  final bool repeat;
  final bool animate;
  final BoxFit fit;

  @override
  Widget build(BuildContext context) {
    final disableAnimations = MediaQuery.disableAnimationsOf(context);
    final effectiveColor = color;

    return SizedBox(
      width: width,
      height: height,
      child: Lottie.asset(
        assetPath,
        width: width,
        height: height,
        fit: fit,
        repeat: repeat,
        animate: animate && !disableAnimations,
        frameRate: const FrameRate(30),
        renderCache: RenderCache.drawingCommands,
        delegates: effectiveColor == null
            ? null
            : LottieDelegates(
                values: <ValueDelegate<dynamic>>[
                  ValueDelegate.color(
                    const <String>['**'],
                    value: effectiveColor,
                  ),
                  ValueDelegate.strokeColor(
                    const <String>['**'],
                    value: effectiveColor,
                  ),
                ],
              ),
        errorBuilder: (context, error, stackTrace) {
          final fallbackColor = effectiveColor ?? const Color(0xFFD4A04A);
          return Center(
            child: Container(
              width: (width ?? 20) * 0.45,
              height: (height ?? 20) * 0.45,
              decoration: BoxDecoration(
                color: fallbackColor.withValues(alpha: 0.75),
                shape: BoxShape.circle,
              ),
            ),
          );
        },
      ),
    );
  }
}
