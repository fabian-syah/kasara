import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import '../animations/solari_stagger_item.dart';
import '../animations/tv_lottie_badge.dart';

class BestSellerCard extends StatelessWidget {
  const BestSellerCard({
    super.key,
    required this.items,
    required this.palette,
    this.pad = 16,
    this.rowGap = 4,
  });

  final List<BestSellerItem> items;
  final TvPalette palette;
  final double pad;
  final double rowGap;

  @override
  Widget build(BuildContext context) {
    final p = palette;
    final top5 = items.take(5).toList(growable: false);

    return Container(
      padding: EdgeInsets.symmetric(
        horizontal: pad,
        vertical: (pad * 0.8).clamp(8.0, 26.0),
      ),
      decoration: BoxDecoration(
        color: p.bgCard,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: p.border),
      ),
      child: LayoutBuilder(
        builder: (context, constraints) {
          final h = constraints.maxHeight;
          final titleSize = (h * 0.068).clamp(10.0, 17.0);
          final textSize = (h * 0.068).clamp(10.0, 19.0);
          final rankSize = (h * 0.072).clamp(11.0, 20.0);

          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                'BEST SELLER',
                style: TextStyle(
                  color: p.textSecondary,
                  fontSize: titleSize,
                  fontWeight: FontWeight.w700,
                  letterSpacing: 1.8,
                ),
              ),
              SizedBox(height: (rowGap * 1.6).clamp(6.0, 16.0)),
              Expanded(
                child: top5.isEmpty
                    ? Column(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          TvLottieBadge.empty(
                            width: (h * 0.34).clamp(32.0, 64.0),
                            height: (h * 0.34).clamp(32.0, 64.0),
                            color: p.textMuted,
                          ),
                          const SizedBox(height: 4),
                          Text(
                            'Belum ada data produk',
                            style: TextStyle(
                              color: p.textMuted,
                              fontSize: textSize,
                            ),
                          ),
                        ],
                      )
                    : Column(
                        children: [
                          for (int i = 0; i < 5; i++) ...[
                            if (i > 0) SizedBox(height: rowGap),
                            Expanded(
                              child: i < top5.length
                                  ? SolariStaggerItem(
                                      key: ValueKey('bs-${top5[i].name}-$i'),
                                      index: i,
                                      offsetY: 8,
                                      child: Container(
                                        padding: EdgeInsets.symmetric(
                                          horizontal:
                                              (pad * 0.72).clamp(8.0, 22.0),
                                        ),
                                        decoration: BoxDecoration(
                                          color: i == 0 ? p.bgHero : p.bgSlat,
                                          borderRadius:
                                              BorderRadius.circular(10),
                                          border: Border.all(
                                            color: i == 0
                                                ? p.borderHero
                                                : (p.isDark
                                                    ? const Color(0xFF26231F)
                                                    : const Color(0xFFDAD4C9)),
                                          ),
                                        ),
                                        child: Row(
                                          children: [
                                            SizedBox(
                                              width: rankSize * 1.4,
                                              child: Text(
                                                '${i + 1}',
                                                textAlign: TextAlign.center,
                                                style: TextStyle(
                                                  color: i == 0
                                                      ? (p.isDark
                                                          ? p.accentBright
                                                          : p.textPrimary)
                                                      : (p.isDark
                                                          ? const Color(
                                                              0xFF7D776D,
                                                            )
                                                          : const Color(
                                                              0xFF635B4F,
                                                            )),
                                                  fontSize: rankSize,
                                                  fontWeight: FontWeight.w900,
                                                  fontFeatures: const [
                                                    FontFeature
                                                        .tabularFigures(),
                                                  ],
                                                ),
                                              ),
                                            ),
                                            const SizedBox(width: 8),
                                            Expanded(
                                              child: Text(
                                                cleanProductLabel(top5[i].name),
                                                maxLines: 1,
                                                overflow: TextOverflow.ellipsis,
                                                style: TextStyle(
                                                  color: p.textPrimary,
                                                  fontSize: textSize,
                                                  fontWeight: FontWeight.w600,
                                                ),
                                              ),
                                            ),
                                            const SizedBox(width: 8),
                                            RichText(
                                              text: TextSpan(
                                                style: TextStyle(
                                                  fontSize: textSize,
                                                  fontFeatures: const [
                                                    FontFeature
                                                        .tabularFigures(),
                                                  ],
                                                ),
                                                children: [
                                                  TextSpan(
                                                    text: '${top5[i].units} ',
                                                    style: TextStyle(
                                                      color: p.isDark
                                                          ? p.accentBright
                                                          : p.textPrimary,
                                                      fontWeight:
                                                          FontWeight.w900,
                                                    ),
                                                  ),
                                                  TextSpan(
                                                    text: 'unit',
                                                    style: TextStyle(
                                                      color: p.textSecondary,
                                                      fontWeight:
                                                          FontWeight.w500,
                                                      fontSize: textSize * 0.85,
                                                    ),
                                                  ),
                                                ],
                                              ),
                                            ),
                                          ],
                                        ),
                                      ),
                                    )
                                  : const SizedBox.shrink(),
                            ),
                          ],
                        ],
                      ),
              ),
            ],
          );
        },
      ),
    );
  }
}
