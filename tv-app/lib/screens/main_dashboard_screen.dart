import 'package:flutter/widgets.dart';

import '../core/tokens.dart';
import '../models/tv_models.dart';
import '../widgets/main/best_seller_card.dart';
import '../widgets/main/category_donut_card.dart';
import '../widgets/main/hourly_chart_card.dart';
import '../widgets/main/podium_section.dart';
import '../widgets/main/ranking_board_card.dart';
import '../widgets/main/total_omset_card.dart';

class MainDashboardScreen extends StatelessWidget {
  const MainDashboardScreen({
    super.key,
    required this.dashboard,
    required this.mainPeriod,
    required this.palette,
    this.saleFlashCount = 0,
    this.gap,
    this.pad,
    this.rowGap,
  });

  final TvDashboardPayload? dashboard;
  final String mainPeriod;
  final TvPalette palette;
  final int saleFlashCount;
  final double? gap;
  final double? pad;
  final double? rowGap;

  @override
  Widget build(BuildContext context) {
    final data = dashboard;
    final emptyLabel = mainPeriod == 'today'
        ? 'Belum ada transaksi hari ini'
        : 'Belum ada transaksi periode ini';

    return LayoutBuilder(
      builder: (context, constraints) {
        final size = constraints.biggest;
        final isCompact = size.width < 900 || size.height > size.width;
        final effGap = gap ?? TvSpacing.gap(size);
        final effPad = pad ?? TvSpacing.pad(size);
        final effRowGap = rowGap ?? TvSpacing.rowGap(size);

        // HP / Tablet responsive vertical scrollable stack (TV 1080p/4K untouched below)
        if (isCompact) {
          return SingleChildScrollView(
            padding: const EdgeInsets.only(bottom: 24),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                SizedBox(
                  height: 112,
                  child: TotalOmsetCard(
                    totalOmset: data?.totalOmset ?? 0,
                    mainPeriod: mainPeriod,
                    month: data?.month,
                    palette: palette,
                    saleFlashCount: saleFlashCount,
                    pad: effPad,
                  ),
                ),
                SizedBox(height: effGap),
                SizedBox(
                  height: 190,
                  child: PodiumSection(
                    podium: data?.podium ?? const [],
                    palette: palette,
                    emptyLabel: emptyLabel,
                    gap: effGap,
                    pad: effPad,
                  ),
                ),
                SizedBox(height: effGap),
                SizedBox(
                  height: 210,
                  child: HourlyChartCard(
                    hourly: data?.hourly ?? const [],
                    chartMode: data?.chartMode ?? 'hourly',
                    palette: palette,
                    pad: effPad,
                    rowGap: effRowGap,
                  ),
                ),
                SizedBox(height: effGap),
                SizedBox(
                  height: 220,
                  child: CategoryDonutCard(
                    categories: data?.categories ?? const [],
                    totalUnits: data?.totalUnits ?? 0,
                    palette: palette,
                    pad: effPad,
                    rowGap: effRowGap,
                  ),
                ),
                SizedBox(height: effGap),
                SizedBox(
                  height: 250,
                  child: BestSellerCard(
                    items: data?.bestSellers ?? const [],
                    palette: palette,
                    pad: effPad,
                    rowGap: effRowGap,
                  ),
                ),
                SizedBox(height: effGap),
                SizedBox(
                  height: 540,
                  child: RankingBoardCard(
                    ranking: data?.ranking ?? const [],
                    pageSize: data?.rankingPageSize ?? 20,
                    palette: palette,
                    pad: effPad,
                    rowGap: effRowGap,
                  ),
                ),
              ],
            ),
          );
        }

        return Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // Left column (~66%): Total Omset / Podium / Chart / Donut + Best Seller
            Expanded(
              flex: 66,
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Expanded(
                    flex: 14,
                    child: TotalOmsetCard(
                      totalOmset: data?.totalOmset ?? 0,
                      mainPeriod: mainPeriod,
                      month: data?.month,
                      palette: palette,
                      saleFlashCount: saleFlashCount,
                      pad: effPad,
                    ),
                  ),
                  SizedBox(height: effGap),
                  Expanded(
                    flex: 24,
                    child: PodiumSection(
                      podium: data?.podium ?? const [],
                      palette: palette,
                      emptyLabel: emptyLabel,
                      gap: effGap,
                      pad: effPad,
                    ),
                  ),
                  SizedBox(height: effGap),
                  Expanded(
                    flex: 26,
                    child: HourlyChartCard(
                      hourly: data?.hourly ?? const [],
                      chartMode: data?.chartMode ?? 'hourly',
                      palette: palette,
                      pad: effPad,
                      rowGap: effRowGap,
                    ),
                  ),
                  SizedBox(height: effGap),
                  Expanded(
                    flex: 36,
                    child: Row(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        Expanded(
                          child: CategoryDonutCard(
                            categories: data?.categories ?? const [],
                            totalUnits: data?.totalUnits ?? 0,
                            palette: palette,
                            pad: effPad,
                            rowGap: effRowGap,
                          ),
                        ),
                        SizedBox(width: effGap),
                        Expanded(
                          child: BestSellerCard(
                            items: data?.bestSellers ?? const [],
                            palette: palette,
                            pad: effPad,
                            rowGap: effRowGap,
                          ),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ),
            SizedBox(width: effGap),
            // Right column (~34%, full height): All Ranking Cabang (20 rows/page)
            Expanded(
              flex: 34,
              child: RankingBoardCard(
                ranking: data?.ranking ?? const [],
                pageSize: data?.rankingPageSize ?? 20,
                palette: palette,
                pad: effPad,
                rowGap: effRowGap,
              ),
            ),
          ],
        );
      },
    );
  }
}
