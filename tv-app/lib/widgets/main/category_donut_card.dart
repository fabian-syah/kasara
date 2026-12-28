import 'dart:math' as math;

import 'package:fl_chart/fl_chart.dart';
import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import '../animations/tv_lottie_badge.dart';

class CategoryDonutCard extends StatelessWidget {
  const CategoryDonutCard({
    super.key,
    required this.categories,
    required this.totalUnits,
    required this.palette,
    this.pad = 16,
    this.rowGap = 4,
  });

  final List<CategoryUnit> categories;
  final int totalUnits;
  final TvPalette palette;
  final double pad;
  final double rowGap;

  List<Color> _stops(bool isDark) => isDark
      ? const [
          Color(0xFFD4A04A),
          Color(0xFFA67A32),
          Color(0xFFE6C583),
          Color(0xFF6E5022),
          Color(0xFF8A847A),
          Color(0xFF4A453E),
        ]
      : const [
          Color(0xFF8F6218),
          Color(0xFFB88435),
          Color(0xFF5E3F0F),
          Color(0xFFC9A96E),
          Color(0xFF6D6558),
          Color(0xFFA39B8E),
        ];

  @override
  Widget build(BuildContext context) {
    final p = palette;
    final colors = _stops(p.isDark);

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
          final legendSize = (h * 0.066).clamp(10.0, 18.0);
          final centerNumSize = (h * 0.14).clamp(16.0, 38.0);
          final centerSubSize = (h * 0.052).clamp(8.0, 14.0);

          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                'UNIT TERJUAL',
                style: TextStyle(
                  color: p.textSecondary,
                  fontSize: titleSize,
                  fontWeight: FontWeight.w700,
                  letterSpacing: 1.8,
                ),
              ),
              SizedBox(height: (rowGap * 1.6).clamp(6.0, 16.0)),
              Expanded(
                child: categories.isEmpty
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
                            'Belum ada data unit',
                            style: TextStyle(
                              color: p.textMuted,
                              fontSize: legendSize,
                            ),
                          ),
                        ],
                      )
                    : Row(
                        children: [
                          Expanded(
                            flex: 44,
                            child: LayoutBuilder(
                              builder: (context, donutConstraints) {
                                final diameter = math.min(
                                  donutConstraints.maxWidth,
                                  donutConstraints.maxHeight,
                                ) *
                                    0.90;
                                final radius = diameter * 0.17;
                                final centerSpace = diameter * 0.32;
                                return Center(
                                  child: SizedBox(
                                    width: diameter,
                                    height: diameter,
                                    child: Stack(
                                      alignment: Alignment.center,
                                      children: [
                                        PieChart(
                                          PieChartData(
                                            sectionsSpace: 2.5,
                                            centerSpaceRadius: centerSpace,
                                            startDegreeOffset: -90,
                                            pieTouchData:
                                                PieTouchData(enabled: false),
                                            sections: [
                                              for (int i = 0;
                                                  i < categories.length;
                                                  i++)
                                                PieChartSectionData(
                                                  value: math.max(
                                                    0.01,
                                                    categories[i]
                                                        .units
                                                        .toDouble(),
                                                  ),
                                                  color:
                                                      colors[i % colors.length],
                                                  radius: radius,
                                                  showTitle: false,
                                                ),
                                            ],
                                          ),
                                          duration:
                                              MediaQuery.disableAnimationsOf(
                                                      context)
                                                  ? Duration.zero
                                                  : const Duration(
                                                      milliseconds: 500,
                                                    ),
                                        ),
                                        Column(
                                          mainAxisSize: MainAxisSize.min,
                                          children: [
                                            Text(
                                              '$totalUnits',
                                              style: TextStyle(
                                                color: p.textPrimary,
                                                fontSize: centerNumSize,
                                                fontWeight: FontWeight.w900,
                                                height: 1.0,
                                                fontFeatures: const [
                                                  FontFeature.tabularFigures(),
                                                ],
                                              ),
                                            ),
                                            Text(
                                              'UNIT',
                                              style: TextStyle(
                                                color: p.textSecondary,
                                                fontSize: centerSubSize,
                                                fontWeight: FontWeight.w700,
                                                letterSpacing: 1.4,
                                              ),
                                            ),
                                          ],
                                        ),
                                      ],
                                    ),
                                  ),
                                );
                              },
                            ),
                          ),
                          SizedBox(width: (pad * 0.7).clamp(8.0, 20.0)),
                          Expanded(
                            flex: 56,
                            child: Column(
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                for (int i = 0;
                                    i < math.min(categories.length, 6);
                                    i++)
                                  Padding(
                                    padding: EdgeInsets.symmetric(
                                      vertical: (rowGap * 0.75).clamp(2.0, 7.0),
                                    ),
                                    child: Row(
                                      children: [
                                        Container(
                                          width: 10,
                                          height: 10,
                                          decoration: BoxDecoration(
                                            color: colors[i % colors.length],
                                            shape: BoxShape.circle,
                                          ),
                                        ),
                                        const SizedBox(width: 8),
                                        Expanded(
                                          child: Text(
                                            categories[i].label,
                                            maxLines: 1,
                                            overflow: TextOverflow.ellipsis,
                                            style: TextStyle(
                                              color: p.isDark
                                                  ? const Color(0xFFDBD6CC)
                                                  : p.textPrimary,
                                              fontSize: legendSize,
                                              fontWeight: FontWeight.w600,
                                            ),
                                          ),
                                        ),
                                        const SizedBox(width: 6),
                                        RichText(
                                          text: TextSpan(
                                            style: TextStyle(
                                              fontSize: legendSize,
                                              fontFeatures: const [
                                                FontFeature.tabularFigures(),
                                              ],
                                            ),
                                            children: [
                                              TextSpan(
                                                text: '${categories[i].units} ',
                                                style: TextStyle(
                                                  color: p.isDark
                                                      ? p.accentBright
                                                      : p.textPrimary,
                                                  fontWeight: FontWeight.w800,
                                                ),
                                              ),
                                              TextSpan(
                                                text: 'unit',
                                                style: TextStyle(
                                                  color: p.textSecondary,
                                                  fontWeight: FontWeight.w400,
                                                ),
                                              ),
                                            ],
                                          ),
                                        ),
                                      ],
                                    ),
                                  ),
                              ],
                            ),
                          ),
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
