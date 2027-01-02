import 'dart:math' as math;

import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import '../animations/solari_flip_text.dart';
import 'menu_shared.dart';

/// Report Angkat Barang secondary menu view (`angkat_barang`).
///
/// Top KPI row shows total transaction count and total value, above the
/// dynamically paginated 2-column branch list ([MenuPaginatedGrid]).
class AngkatBarangView extends StatelessWidget {
  const AngkatBarangView({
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
    final data = payload.angkatBarang;
    final branches = data?.branches ?? const <AngkatBarangBranch>[];

    return LayoutBuilder(
      builder: (context, constraints) {
        final vmin = math.min(constraints.maxWidth, constraints.maxHeight) / 100.0;
        final gap = (vmin * 1.8).clamp(8.0, 26.0);
        final padX = (constraints.maxWidth * 0.022).clamp(16.0, 34.0);
        final padY = (constraints.maxHeight * 0.018).clamp(10.0, 20.0);
        final labelSize = (constraints.maxHeight * 0.021).clamp(11.0, 16.0);
        final valueSize = (constraints.maxHeight * 0.058).clamp(24.0, 52.0);

        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // Summary KPI cards
            Row(
              children: [
                Expanded(
                  child: Container(
                    padding: EdgeInsets.symmetric(
                      horizontal: padX,
                      vertical: padY,
                    ),
                    decoration: BoxDecoration(
                      color: palette.bgCard,
                      borderRadius: BorderRadius.circular(16),
                      border: Border.all(color: palette.border),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'TOTAL TRANSAKSI',
                          style: TextStyle(
                            color: palette.textSecondary,
                            fontSize: labelSize,
                            fontWeight: FontWeight.w700,
                            letterSpacing: 1.6,
                          ),
                        ),
                        const SizedBox(height: 4),
                        FittedBox(
                          fit: BoxFit.scaleDown,
                          alignment: Alignment.centerLeft,
                          child: SolariFlipText(
                            '${data?.totalCount ?? 0}',
                            style: TextStyle(
                              color: palette.textPrimary,
                              fontSize: valueSize,
                              fontWeight: FontWeight.w900,
                              height: 1.1,
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
                SizedBox(width: gap),
                Expanded(
                  child: Container(
                    padding: EdgeInsets.symmetric(
                      horizontal: padX,
                      vertical: padY,
                    ),
                    decoration: BoxDecoration(
                      color: palette.bgHero,
                      borderRadius: BorderRadius.circular(16),
                      border: Border.all(color: palette.borderHero),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          'TOTAL NILAI ANGKAT BARANG',
                          style: TextStyle(
                            color: palette.textSecondary,
                            fontSize: labelSize,
                            fontWeight: FontWeight.w700,
                            letterSpacing: 1.6,
                          ),
                        ),
                        const SizedBox(height: 4),
                        FittedBox(
                          fit: BoxFit.scaleDown,
                          alignment: Alignment.centerLeft,
                          child: SolariFlipText(
                            formatRupiah(data?.totalAmount ?? 0),
                            style: TextStyle(
                              color: palette.accentBright,
                              fontSize: valueSize,
                              fontWeight: FontWeight.w900,
                              height: 1.1,
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ],
            ),
            SizedBox(height: gap),
            // Branch list
            Expanded(
              child: MenuPaginatedGrid<AngkatBarangBranch>(
                items: branches,
                palette: palette,
                resetKey: 'angkat_barang-$period',
                emptyMessage: 'Belum ada data angkat barang',
                onPageChanged: onPageChanged,
                itemBuilder: (context, branch, rowHeight, globalIndex) {
                  final nameFontSize = (rowHeight * 0.36).clamp(15.0, 32.0);
                  final countFontSize = (rowHeight * 0.30).clamp(13.0, 26.0);
                  final amountFontSize = (rowHeight * 0.36).clamp(15.0, 32.0);
                  final rowPadX = (rowHeight * 0.34).clamp(14.0, 34.0);
                  final innerGap = (rowHeight * 0.2).clamp(10.0, 18.0);

                  return Container(
                    padding: EdgeInsets.symmetric(horizontal: rowPadX),
                    decoration: BoxDecoration(
                      color: palette.bgSlat,
                      borderRadius: BorderRadius.circular(12),
                      border: Border.all(color: palette.border),
                    ),
                    child: Row(
                      children: [
                        Expanded(
                          child: Text(
                            branch.branchName.toUpperCase(),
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
                        SizedBox(width: innerGap),
                        Text(
                          '${branch.abCount}x',
                          style: TextStyle(
                            color: palette.textSecondary,
                            fontSize: countFontSize,
                            fontWeight: FontWeight.w700,
                            fontFeatures: const [FontFeature.tabularFigures()],
                          ),
                        ),
                        SizedBox(width: innerGap),
                        Text(
                          formatRupiah(branch.abAmount),
                          style: TextStyle(
                            color: palette.accentBright,
                            fontSize: amountFontSize,
                            fontWeight: FontWeight.w900,
                            fontFeatures: const [FontFeature.tabularFigures()],
                          ),
                        ),
                      ],
                    ),
                  );
                },
              ),
            ),
          ],
        );
      },
    );
  }
}
