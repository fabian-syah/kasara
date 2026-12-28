import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import 'menu_shared.dart';

/// Branch Summary secondary menu view (`branch_summary`).
///
/// Renders a dynamically paginated, full-height 2-column table of all branches
/// (rank, name, unit count, sales omset) with 8s auto-page rotation so every
/// branch from rank 1 to last is reachable without scrolling.
class BranchSummaryView extends StatelessWidget {
  const BranchSummaryView({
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
    final branches = payload.branchSummary ?? const <BranchSummaryItem>[];

    return MenuPaginatedGrid<BranchSummaryItem>(
      items: branches,
      palette: palette,
      resetKey: 'branch_summary-$period',
      emptyMessage: 'Belum ada data rangkuman cabang',
      onPageChanged: onPageChanged,
      useMonospaceCard: true,
      itemBuilder: (context, branch, rowHeight, globalIndex) {
        final isTop3 = branch.rank <= 3;
        final bg = isTop3 ? palette.bgHero : palette.bgSlat;
        final border = isTop3 ? palette.borderHero : palette.border;
        final rankColor = isTop3 ? palette.accentBright : palette.textSecondary;
        final omsetColor = isTop3 ? palette.accentBright : palette.textPrimary;

        final rankFontSize = (rowHeight * 0.34).clamp(14.0, 29.0);
        final nameFontSize = (rowHeight * 0.36).clamp(15.0, 32.0);
        final unitFontSize = (rowHeight * 0.30).clamp(13.0, 26.0);
        final omsetFontSize = (rowHeight * 0.36).clamp(15.0, 32.0);
        final rowPadX = (rowHeight * 0.34).clamp(14.0, 34.0);
        final gap = (rowHeight * 0.2).clamp(10.0, 18.0);

        return Container(
          padding: EdgeInsets.symmetric(horizontal: rowPadX),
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
                  branch.rank.toString().padLeft(2, '0'),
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
                  branch.name.toUpperCase(),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    color: palette.textPrimary,
                    fontSize: nameFontSize,
                    fontWeight: FontWeight.w700,
                    letterSpacing: 0.4,
                  ),
                ),
              ),
              SizedBox(width: gap),
              Text(
                '${branch.unitCount}u',
                textAlign: TextAlign.right,
                style: TextStyle(
                  color: palette.textSecondary,
                  fontSize: unitFontSize,
                  fontWeight: FontWeight.w700,
                  fontFeatures: const [FontFeature.tabularFigures()],
                ),
              ),
              SizedBox(width: gap),
              Text(
                formatRupiah(branch.salesOmset),
                textAlign: TextAlign.right,
                style: TextStyle(
                  color: omsetColor,
                  fontSize: omsetFontSize,
                  fontWeight: FontWeight.w900,
                  fontFeatures: const [FontFeature.tabularFigures()],
                ),
              ),
            ],
          ),
        );
      },
    );
  }
}
