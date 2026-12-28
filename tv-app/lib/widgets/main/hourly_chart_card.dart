import 'dart:math' as math;

import 'package:fl_chart/fl_chart.dart';
import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';

class HourlyChartCard extends StatelessWidget {
  const HourlyChartCard({
    super.key,
    required this.hourly,
    required this.chartMode,
    required this.palette,
    this.pad = 16,
    this.rowGap = 4,
  });

  final List<HourlyPoint> hourly;
  final String chartMode;
  final TvPalette palette;
  final double pad;
  final double rowGap;

  @override
  Widget build(BuildContext context) {
    final p = palette;
    final title = chartMode == 'daily'
        ? 'OMSET PER TANGGAL'
        : 'OMSET PER JAM (05.00 – 04.59 WIB)';

    final todayWib = businessDateWib(nowWib());
    final spots = <FlSpot>[];
    double maxVal = 0;

    for (int i = 0; i < hourly.length; i++) {
      final point = hourly[i];
      if (chartMode == 'daily' &&
          point.date != null &&
          point.date!.isNotEmpty &&
          point.date!.compareTo(todayWib) > 0) {
        continue;
      }
      final y = math.max(0.0, point.salesOmset.toDouble());
      spots.add(FlSpot(i.toDouble(), y));
      if (y > maxVal) maxVal = y;
    }

    final maxY = maxVal <= 0 ? 1000000.0 : maxVal * 1.15;
    final intervalY = maxY / 4;
    final maxX = hourly.length > 1 ? (hourly.length - 1).toDouble() : 1.0;

    return Container(
      padding: EdgeInsets.symmetric(
        horizontal: pad,
        vertical: (pad * 0.7).clamp(8.0, 26.0),
      ),
      decoration: BoxDecoration(
        color: p.bgCard,
        borderRadius: BorderRadius.circular(16),
        border: Border.all(color: p.border),
      ),
      child: LayoutBuilder(
        builder: (context, constraints) {
          final h = constraints.maxHeight;
          final titleSize = (h * 0.08).clamp(10.0, 17.0);
          final axisSize = (h * 0.068).clamp(9.0, 14.0);
          final xStep = hourly.length > 24
              ? 3
              : hourly.length > 14
                  ? 2
                  : 1;

          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Text(
                    title,
                    style: TextStyle(
                      color: p.textSecondary,
                      fontSize: titleSize,
                      fontWeight: FontWeight.w700,
                      letterSpacing: 1.8,
                    ),
                  ),
                  Container(
                    width: 9,
                    height: 9,
                    decoration: BoxDecoration(
                      color: p.accent,
                      shape: BoxShape.circle,
                    ),
                  ),
                ],
              ),
              SizedBox(height: (rowGap * 1.6).clamp(6.0, 16.0)),
              Expanded(
                child: hourly.isEmpty
                    ? Center(
                        child: Text(
                          'Belum ada data grafik',
                          style: TextStyle(
                            color: p.textMuted,
                            fontSize: axisSize + 2,
                          ),
                        ),
                      )
                    : LineChart(
                        LineChartData(
                          minX: 0,
                          maxX: maxX,
                          minY: 0,
                          maxY: maxY,
                          clipData: const FlClipData.all(),
                          gridData: FlGridData(
                            show: true,
                            drawVerticalLine: true,
                            horizontalInterval: intervalY,
                            verticalInterval: math.max(1.0, xStep.toDouble()),
                            getDrawingHorizontalLine: (_) => FlLine(
                              color: p.gridLine,
                              strokeWidth: 1,
                            ),
                            getDrawingVerticalLine: (_) => FlLine(
                              color: p.gridLine,
                              strokeWidth: 1,
                            ),
                          ),
                          borderData: FlBorderData(show: false),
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
                                reservedSize: (constraints.maxWidth * 0.068)
                                    .clamp(42.0, 74.0),
                                interval: intervalY,
                                getTitlesWidget: (value, meta) {
                                  if (value > maxY * 0.99 && value > 0) {
                                    return const SizedBox.shrink();
                                  }
                                  return SideTitleWidget(
                                    meta: meta,
                                    space: 6,
                                    child: Text(
                                      formatAxisCurrency(value),
                                      style: TextStyle(
                                        color: p.textSecondary,
                                        fontSize: axisSize,
                                        fontWeight: FontWeight.w600,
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
                                reservedSize: (axisSize * 1.9).clamp(18.0, 30.0),
                                interval: 1,
                                getTitlesWidget: (value, meta) {
                                  final idx = value.round();
                                  if ((value - idx).abs() > 0.05) {
                                    return const SizedBox.shrink();
                                  }
                                  if (idx < 0 || idx >= hourly.length) {
                                    return const SizedBox.shrink();
                                  }
                                  if (idx % xStep != 0 &&
                                      idx != hourly.length - 1) {
                                    return const SizedBox.shrink();
                                  }
                                  return SideTitleWidget(
                                    meta: meta,
                                    space: 4,
                                    child: Text(
                                      hourly[idx].hour,
                                      style: TextStyle(
                                        color: p.textSecondary,
                                        fontSize: axisSize,
                                        fontWeight: FontWeight.w600,
                                      ),
                                    ),
                                  );
                                },
                              ),
                            ),
                          ),
                          lineTouchData: LineTouchData(
                            enabled: true,
                            touchTooltipData: LineTouchTooltipData(
                              getTooltipColor: (_) => const Color(0xFF1A1917),
                              getTooltipItems: (touchedSpots) {
                                return touchedSpots
                                    .map(
                                      (s) => LineTooltipItem(
                                        formatRupiah(s.y),
                                        TextStyle(
                                          color: p.accentBright,
                                          fontWeight: FontWeight.w700,
                                          fontSize: axisSize + 1,
                                        ),
                                      ),
                                    )
                                    .toList();
                              },
                            ),
                          ),
                          lineBarsData: [
                            if (spots.isNotEmpty)
                              LineChartBarData(
                                spots: spots,
                                isCurved: true,
                                curveSmoothness: 0.28,
                                preventCurveOverShooting: true,
                                color: p.accent,
                                barWidth: 2.5,
                                isStrokeCapRound: true,
                                dotData: FlDotData(
                                  show: true,
                                  getDotPainter: (_, _, _, _) =>
                                      FlDotCirclePainter(
                                    radius: 2.5,
                                    color: p.accent,
                                    strokeWidth: 1.0,
                                    strokeColor: p.bgCard,
                                  ),
                                ),
                                belowBarData: BarAreaData(
                                  show: true,
                                  gradient: LinearGradient(
                                    begin: Alignment.topCenter,
                                    end: Alignment.bottomCenter,
                                    colors: [
                                      p.accentSoftBg,
                                      p.accentZeroBg,
                                    ],
                                  ),
                                ),
                              ),
                          ],
                        ),
                        duration: MediaQuery.disableAnimationsOf(context)
                            ? Duration.zero
                            : const Duration(milliseconds: 450),
                        curve: Curves.easeOutCubic,
                      ),
              ),
            ],
          );
        },
      ),
    );
  }
}
