import 'dart:math' as math;

import 'package:fl_chart/fl_chart.dart';
import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import '../animations/solari_flip_text.dart';
import 'menu_shared.dart';

/// Monthly Omset secondary menu view (`monthly_omset`).
///
/// Uses `fl_chart` [BarChart] with `minY: 0`, skips future dates when viewing
/// the current month (never draws future dates as 0), and formats Y-axis ticks
/// consistently with [formatAxisCurrency].
class MonthlyOmsetView extends StatelessWidget {
  const MonthlyOmsetView({
    super.key,
    required this.payload,
    required this.period,
    required this.palette,
    required this.nowWib,
  });

  final SecondaryMenuPayload payload;
  final String period;
  final TvPalette palette;
  final DateTime nowWib;

  bool get _isCurrentMonth => period == 'this_month' || period == 'current';

  @override
  Widget build(BuildContext context) {
    final monthly = payload.monthlyOmset;
    if (monthly == null || monthly.daily.isEmpty) {
      return MenuEmptyState(
        palette: palette,
        message: 'Belum ada data omset bulanan',
      );
    }

    final periodLabel = _isCurrentMonth ? 'Bulan Ini' : 'Bulan Lalu';
    final todayWibDate = businessDateWib(nowWib);

    // Build daily bars; omit barRods on future dates in current month so they
    // are never rendered as zero-value bars.
    final visibleValues = <double>[];
    final daily = monthly.daily;
    for (final day in daily) {
      final isFuture = _isCurrentMonth &&
          day.date.isNotEmpty &&
          day.date.compareTo(todayWibDate) > 0;
      if (!isFuture) {
        visibleValues.add(math.max(0.0, day.salesOmset.toDouble()));
      }
    }

    final rawMax = visibleValues.isEmpty
        ? 0.0
        : visibleValues.reduce(math.max);
    final chartMaxY = rawMax <= 0 ? 1000000.0 : rawMax * 1.15;
    final yInterval = _niceInterval(chartMaxY);

    return LayoutBuilder(
      builder: (context, constraints) {
        final vmin = math.min(constraints.maxWidth, constraints.maxHeight) / 100.0;
        final gap = (vmin * 1.8).clamp(8.0, 26.0);
        final heroPadX = (constraints.maxWidth * 0.022).clamp(16.0, 36.0);
        final heroPadY = (constraints.maxHeight * 0.02).clamp(10.0, 22.0);
        final labelSize = (constraints.maxHeight * 0.022).clamp(11.0, 16.0);
        final amountSize = (constraints.maxHeight * 0.072).clamp(28.0, 62.0);
        final chartPad = (constraints.maxHeight * 0.024).clamp(12.0, 26.0);
        final axisFontSize = (constraints.maxHeight * 0.021).clamp(10.0, 15.0);
        final barWidth = ((constraints.maxWidth - 110) /
                math.max(1, daily.length) *
                0.62)
            .clamp(6.0, 32.0);

        final barGroups = <BarChartGroupData>[];
        for (var i = 0; i < daily.length; i++) {
          final day = daily[i];
          final isFuture = _isCurrentMonth &&
              day.date.isNotEmpty &&
              day.date.compareTo(todayWibDate) > 0;
          barGroups.add(
            BarChartGroupData(
              x: i,
              barRods: isFuture
                  ? const []
                  : [
                      BarChartRodData(
                        toY: math.max(0.0, day.salesOmset.toDouble()),
                        color: palette.accent,
                        width: barWidth,
                        borderRadius: const BorderRadius.vertical(
                          top: Radius.circular(6),
                        ),
                      ),
                    ],
            ),
          );
        }

        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // Hero total omset card
            Container(
              padding: EdgeInsets.symmetric(
                horizontal: heroPadX,
                vertical: heroPadY,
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
                    'TOTAL OMSET $periodLabel'.toUpperCase(),
                    style: TextStyle(
                      color: palette.textSecondary,
                      fontSize: labelSize,
                      fontWeight: FontWeight.w700,
                      letterSpacing: 1.8,
                    ),
                  ),
                  const SizedBox(height: 6),
                  FittedBox(
                    fit: BoxFit.scaleDown,
                    alignment: Alignment.centerLeft,
                    child: SolariFlipText(
                      formatRupiah(monthly.totalOmset),
                      style: TextStyle(
                        color: palette.accentBright,
                        fontSize: amountSize,
                        fontWeight: FontWeight.w900,
                        height: 1.05,
                        letterSpacing: -0.5,
                      ),
                    ),
                  ),
                ],
              ),
            ),
            SizedBox(height: gap),
            // Daily bar chart
            Expanded(
              child: Container(
                padding: EdgeInsets.fromLTRB(
                  chartPad * 0.7,
                  chartPad * 1.1,
                  chartPad,
                  chartPad * 0.7,
                ),
                decoration: BoxDecoration(
                  color: palette.bgCard,
                  borderRadius: BorderRadius.circular(16),
                  border: Border.all(color: palette.border),
                ),
                child: BarChart(
                  BarChartData(
                    minY: 0,
                    maxY: (chartMaxY / yInterval).ceil() * yInterval,
                    alignment: BarChartAlignment.spaceAround,
                    barGroups: barGroups,
                    gridData: FlGridData(
                      show: true,
                      drawVerticalLine: false,
                      horizontalInterval: yInterval,
                      getDrawingHorizontalLine: (_) => FlLine(
                        color: palette.gridLine,
                        strokeWidth: 1,
                      ),
                    ),
                    borderData: FlBorderData(show: false),
                    barTouchData: BarTouchData(
                      enabled: true,
                      touchTooltipData: BarTouchTooltipData(
                        getTooltipColor: (_) => palette.bgSlat,
                        tooltipBorder: BorderSide(color: palette.borderHero),
                        getTooltipItem: (group, groupIndex, rod, rodIndex) {
                          final idx = group.x;
                          final dayLabel = (idx >= 0 && idx < daily.length)
                              ? daily[idx].date
                              : '';
                          return BarTooltipItem(
                            '$dayLabel\n${formatRupiah(rod.toY)}',
                            TextStyle(
                              color: palette.accentBright,
                              fontWeight: FontWeight.w700,
                              fontSize: axisFontSize,
                            ),
                          );
                        },
                      ),
                    ),
                    titlesData: FlTitlesData(
                      topTitles: const AxisTitles(
                        sideTitles: SideTitles(showTitles: false),
                      ),
                      rightTitles: const AxisTitles(
                        sideTitles: SideTitles(showTitles: false),
                      ),
                      leftTitles: AxisTitles(
                        sideTitles: SideTitles(
                          showTitles: true,
                          reservedSize: (constraints.maxWidth * 0.055)
                              .clamp(56.0, 88.0),
                          interval: yInterval,
                          getTitlesWidget: (value, meta) {
                            if (value < 0) return const SizedBox.shrink();
                            return SideTitleWidget(
                              meta: meta,
                              space: 8,
                              child: Text(
                                formatAxisCurrency(value),
                                style: TextStyle(
                                  color: palette.textSecondary,
                                  fontSize: axisFontSize,
                                  fontWeight: FontWeight.w700,
                                  fontFeatures: const [
                                    FontFeature.tabularFigures(),
                                  ],
                                ),
                              ),
                            );
                          },
                        ),
                      ),
                      bottomTitles: AxisTitles(
                        sideTitles: SideTitles(
                          showTitles: true,
                          reservedSize: axisFontSize + 14,
                          getTitlesWidget: (value, meta) {
                            final idx = value.toInt();
                            if (idx < 0 || idx >= daily.length) {
                              return const SizedBox.shrink();
                            }
                            final rawDate = daily[idx].date;
                            final label = rawDate.length >= 2
                                ? rawDate.substring(rawDate.length - 2)
                                : rawDate;
                            final isFuture = _isCurrentMonth &&
                                rawDate.isNotEmpty &&
                                rawDate.compareTo(todayWibDate) > 0;
                            return SideTitleWidget(
                              meta: meta,
                              space: 6,
                              child: Text(
                                label,
                                style: TextStyle(
                                  color: isFuture
                                      ? palette.textMuted
                                      : palette.textSecondary,
                                  fontSize: axisFontSize,
                                  fontWeight: FontWeight.w700,
                                  fontFeatures: const [
                                    FontFeature.tabularFigures(),
                                  ],
                                ),
                              ),
                            );
                          },
                        ),
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ],
        );
      },
    );
  }

  static double _niceInterval(double maxY) {
    if (maxY <= 0) return 100000;
    final raw = maxY / 4.0;
    final exp = math.pow(10, (math.log(raw) / math.ln10).floor()).toDouble();
    final frac = raw / exp;
    final double nice;
    if (frac <= 1.5) {
      nice = 1.0;
    } else if (frac <= 3.0) {
      nice = 2.0;
    } else if (frac <= 7.0) {
      nice = 5.0;
    } else {
      nice = 10.0;
    }
    return nice * exp;
  }
}
