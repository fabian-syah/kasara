import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../animations/solari_flip_text.dart';

class TotalOmsetCard extends StatefulWidget {
  const TotalOmsetCard({
    super.key,
    required this.totalOmset,
    required this.mainPeriod,
    required this.palette,
    this.month,
    this.saleFlashCount = 0,
    this.pad = 16,
  });

  final num totalOmset;
  final String mainPeriod;
  final String? month;
  final TvPalette palette;
  final int saleFlashCount;
  final double pad;

  @override
  State<TotalOmsetCard> createState() => _TotalOmsetCardState();
}

class _TotalOmsetCardState extends State<TotalOmsetCard>
    with SingleTickerProviderStateMixin {
  late final AnimationController _flashController;
  late final Animation<double> _scaleAnim;
  late final Animation<double> _opacityAnim;

  @override
  void initState() {
    super.initState();
    _flashController = AnimationController(
      vsync: this,
      duration: const Duration(milliseconds: 700),
    );
    _scaleAnim = TweenSequence<double>([
      TweenSequenceItem(
        tween: Tween(begin: 1.0, end: 1.012)
            .chain(CurveTween(curve: Curves.easeOut)),
        weight: 30,
      ),
      TweenSequenceItem(
        tween: Tween(begin: 1.012, end: 1.0)
            .chain(CurveTween(curve: Curves.easeInOut)),
        weight: 70,
      ),
    ]).animate(_flashController);
    _opacityAnim = TweenSequence<double>([
      TweenSequenceItem(tween: Tween(begin: 1.0, end: 0.88), weight: 25),
      TweenSequenceItem(tween: Tween(begin: 0.88, end: 1.0), weight: 75),
    ]).animate(_flashController);
  }

  @override
  void didUpdateWidget(covariant TotalOmsetCard oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.saleFlashCount > oldWidget.saleFlashCount &&
        !MediaQuery.disableAnimationsOf(context)) {
      _flashController.forward(from: 0);
    }
  }

  @override
  void dispose() {
    _flashController.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final p = widget.palette;
    final subtitle = widget.mainPeriod == 'today'
        ? 'PERIODE 05.00 – 05.00 WIB'
        : (formatMonthId(widget.month).isNotEmpty
            ? formatMonthId(widget.month).toUpperCase()
            : 'PERIODE BULANAN');

    return AnimatedBuilder(
      animation: _flashController,
      builder: (context, child) {
        final disableAnim = MediaQuery.disableAnimationsOf(context);
        if (disableAnim) return child!;
        return Transform.scale(
          scale: _scaleAnim.value,
          child: Opacity(opacity: _opacityAnim.value, child: child),
        );
      },
      child: LayoutBuilder(
        builder: (context, constraints) {
          final h = constraints.maxHeight;
          final titleSize = (h * 0.16).clamp(11.0, 22.0);
          final subSize = (h * 0.12).clamp(9.0, 16.0);
          final valueSize = (h * 0.52).clamp(24.0, 74.0);

          return Container(
            padding: EdgeInsets.symmetric(
              horizontal: widget.pad * 1.15,
              vertical: (widget.pad * 0.65).clamp(6.0, 24.0),
            ),
            decoration: BoxDecoration(
              color: p.bgHero,
              borderRadius: BorderRadius.circular(16),
              border: Border.all(color: p.borderHero, width: 1.4),
            ),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.center,
              children: [
                Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      'TOTAL OMSET',
                      style: TextStyle(
                        color: p.isDark
                            ? const Color(0xFFB3A895)
                            : const Color(0xFF3B342B),
                        fontSize: titleSize,
                        fontWeight: FontWeight.w800,
                        letterSpacing: 2.2,
                        height: 1.05,
                      ),
                    ),
                    SizedBox(height: (h * 0.05).clamp(2.0, 6.0)),
                    Text(
                      subtitle,
                      style: TextStyle(
                        color: p.textSecondary,
                        fontSize: subSize,
                        fontWeight: FontWeight.w600,
                        letterSpacing: 1.4,
                        height: 1.05,
                      ),
                    ),
                  ],
                ),
                const SizedBox(width: 16),
                Expanded(
                  child: Align(
                    alignment: Alignment.centerRight,
                    child: FittedBox(
                      fit: BoxFit.scaleDown,
                      alignment: Alignment.centerRight,
                      child: SolariFlipText(
                        formatRupiah(widget.totalOmset),
                        textAlign: TextAlign.right,
                        maxLines: 1,
                        overflow: TextOverflow.clip,
                        style: TextStyle(
                          color: p.isDark ? p.accentBright : p.textPrimary,
                          fontSize: valueSize,
                          fontWeight: FontWeight.w900,
                          letterSpacing: -0.5,
                          height: 1.0,
                        ),
                      ),
                    ),
                  ),
                ),
              ],
            ),
          );
        },
      ),
    );
  }
}
