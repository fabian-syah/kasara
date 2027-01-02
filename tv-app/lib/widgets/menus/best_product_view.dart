import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import 'menu_shared.dart';

/// Best Product secondary menu view (`best_product`).
///
/// Uses [MenuPaginatedGrid] (dynamic height-based pagination via LayoutBuilder,
/// 8s auto-rotation, full-height even rows) and [cleanProductLabel] so `iPhone`
/// renders cleanly without `™`.
class BestProductView extends StatelessWidget {
  const BestProductView({
    super.key,
    required this.payload,
    required this.period,
    required this.palette,
    this.onPageChanged,
  });

  final SecondaryMenuPayload payload;
  final String period;
  final TvPalette palette;
  final void Function(int activePage, int totalPages)? onPageChanged;

  @override
  Widget build(BuildContext context) {
    final items = payload.bestProducts ?? const <BestProductItem>[];

    return MenuPaginatedGrid<BestProductItem>(
      items: items,
      palette: palette,
      resetKey: 'best_product-$period',
      emptyMessage: 'Belum ada data produk terlaris',
      onPageChanged: onPageChanged,
      itemBuilder: (context, item, rowHeight, globalIndex) {
        final isTop3 = item.rank <= 3;
        final bg = isTop3 ? palette.bgHero : palette.bgSlat;
        final border = isTop3 ? palette.borderHero : palette.border;
        final rankColor = isTop3 ? palette.accentBright : palette.textSecondary;

        final rankFontSize = (rowHeight * 0.34).clamp(15.0, 30.0);
        final nameFontSize = (rowHeight * 0.38).clamp(16.0, 34.0);
        final unitFontSize = (rowHeight * 0.38).clamp(16.0, 34.0);
        final padX = (rowHeight * 0.34).clamp(14.0, 34.0);
        final gap = (rowHeight * 0.2).clamp(10.0, 20.0);

        return Container(
          padding: EdgeInsets.symmetric(horizontal: padX),
          decoration: BoxDecoration(
            color: bg,
            borderRadius: BorderRadius.circular(12),
            border: Border.all(color: border),
          ),
          child: Row(
            children: [
              SizedBox(
                width: (rankFontSize * 2.1).clamp(34.0, 62.0),
                child: Text(
                  item.rank.toString().padLeft(2, '0'),
                  style: TextStyle(
                    color: rankColor,
                    fontSize: rankFontSize,
                    fontWeight: FontWeight.w900,
                    fontFeatures: const [FontFeature.tabularFigures()],
                  ),
                ),
              ),
              SizedBox(width: gap * 0.4),
              Expanded(
                child: Text(
                  cleanProductLabel(item.name),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    color: palette.textPrimary,
                    fontSize: nameFontSize,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              SizedBox(width: gap),
              RichText(
                maxLines: 1,
                text: TextSpan(
                  children: [
                    TextSpan(
                      text: '${item.units} ',
                      style: TextStyle(
                        color: palette.accentBright,
                        fontSize: unitFontSize,
                        fontWeight: FontWeight.w900,
                        fontFeatures: const [FontFeature.tabularFigures()],
                      ),
                    ),
                    TextSpan(
                      text: 'unit',
                      style: TextStyle(
                        color: palette.textSecondary,
                        fontSize: unitFontSize * 0.72,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        );
      },
    );
  }
}
