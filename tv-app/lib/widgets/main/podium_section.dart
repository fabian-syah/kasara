import 'package:flutter/widgets.dart';

import '../../core/tokens.dart';
import '../../models/tv_models.dart';
import '../animations/solari_flip_text.dart';
import '../animations/solari_stagger_item.dart';
import '../animations/tv_lottie_badge.dart';

class PodiumSection extends StatelessWidget {
  const PodiumSection({
    super.key,
    required this.podium,
    required this.palette,
    this.emptyLabel = 'Belum ada transaksi hari ini',
    this.gap = 12,
    this.pad = 16,
  });

  final List<BranchRank> podium;
  final TvPalette palette;
  final String emptyLabel;
  final double gap;
  final double pad;

  List<BranchRank> _orderedTwoOneThree(List<BranchRank> items) {
    if (items.length <= 1) return items;
    BranchRank? r1;
    BranchRank? r2;
    BranchRank? r3;
    final rest = <BranchRank>[];
    for (final item in items) {
      if (item.rank == 1 && r1 == null) {
        r1 = item;
      } else if (item.rank == 2 && r2 == null) {
        r2 = item;
      } else if (item.rank == 3 && r3 == null) {
        r3 = item;
      } else {
        rest.add(item);
      }
    }
    final ordered = <BranchRank>[];
    if (r2 != null) ordered.add(r2);
    if (r1 != null) ordered.add(r1);
    if (r3 != null) ordered.add(r3);
    ordered.addAll(rest);
    return ordered.take(3).toList(growable: false);
  }

  @override
  Widget build(BuildContext context) {
    final p = palette;

    if (podium.isEmpty) {
      return Container(
        width: double.infinity,
        height: double.infinity,
        padding: EdgeInsets.symmetric(horizontal: pad, vertical: pad * 0.5),
        decoration: BoxDecoration(
          color: p.bgCard,
          borderRadius: BorderRadius.circular(16),
          border: Border.all(color: p.border),
        ),
        child: LayoutBuilder(
          builder: (context, constraints) {
            final badgeSize = (constraints.maxHeight * 0.42).clamp(32.0, 72.0);
            final fontSize = (constraints.maxHeight * 0.14).clamp(12.0, 24.0);
            return Column(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                TvLottieBadge.empty(
                  width: badgeSize,
                  height: badgeSize,
                  color: p.textMuted,
                ),
                const SizedBox(height: 6),
                Text(
                  emptyLabel,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    color: p.textSecondary,
                    fontSize: fontSize,
                    fontWeight: FontWeight.w700,
                    letterSpacing: 1.6,
                  ),
                ),
              ],
            );
          },
        ),
      );
    }

    final slots = _orderedTwoOneThree(podium);

    return LayoutBuilder(
      builder: (context, constraints) {
        final maxH = constraints.maxHeight;
        return Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            for (int i = 0; i < slots.length; i++) ...[
              if (i > 0) SizedBox(width: gap),
              Expanded(
                child: _PodiumCard(
                  item: slots[i],
                  maxHeight: maxH,
                  palette: p,
                  pad: pad,
                ),
              ),
            ],
          ],
        );
      },
    );
  }
}

class _PodiumCard extends StatelessWidget {
  const _PodiumCard({
    required this.item,
    required this.maxHeight,
    required this.palette,
    required this.pad,
  });

  final BranchRank item;
  final double maxHeight;
  final TvPalette palette;
  final double pad;

  @override
  Widget build(BuildContext context) {
    final p = palette;
    final rank = item.rank;

    final double heightFactor = rank == 1
        ? 1.0
        : rank == 2
            ? 0.92
            : 0.86;
    final Color cardBg = rank == 1
        ? p.bgHero
        : p.isDark
            ? (rank == 2 ? const Color(0xFF161513) : const Color(0xFF141311))
            : p.bgCard;
    final Color borderColor = rank == 1
        ? p.borderHero
        : p.isDark
            ? (rank == 2 ? const Color(0xFF332F29) : p.border)
            : p.border;
    final Color badgeBg = rank == 1
        ? p.badgeBg
        : rank == 2
            ? (p.isDark ? const Color(0xFFD8D2C7) : const Color(0xFF36312A))
            : (p.isDark ? const Color(0xFF4F483E) : const Color(0xFF635B4F));
    final Color badgeFg = rank == 1
        ? p.badgeText
        : rank == 2
            ? (p.isDark ? const Color(0xFF141311) : const Color(0xFFF6F4EF))
            : (p.isDark ? const Color(0xFFEBE8E2) : const Color(0xFFF6F4EF));
    final Color numberColor = rank == 1
        ? (p.isDark ? p.accentBright : p.textPrimary)
        : rank == 2
            ? p.textPrimary
            : (p.isDark ? const Color(0xFFD8D2C7) : const Color(0xFF2B2620));

    final cardH = maxHeight * heightFactor;
    final badgeDim = (cardH * 0.22).clamp(20.0, 40.0);
    final topLabelSize = (cardH * 0.095).clamp(9.0, 15.0);
    final nameSize = (cardH * 0.14).clamp(12.0, 26.0);
    final omsetSize = (cardH * 0.18).clamp(13.0, 32.0);
    final watermarkSize = (cardH * 0.62).clamp(42.0, 118.0);
    final staggerIdx = rank == 1 ? 0 : (rank == 2 ? 1 : 2);

    return SolariStaggerItem(
      index: staggerIdx,
      offsetY: 16,
      child: SizedBox(
        height: cardH,
        child: Container(
          decoration: BoxDecoration(
            color: cardBg,
            borderRadius: BorderRadius.circular(16),
            border: Border.all(color: borderColor, width: rank == 1 ? 1.4 : 1.0),
          ),
          clipBehavior: Clip.antiAlias,
          child: Stack(
            children: [
              Positioned(
                right: 8,
                top: -4,
                child: IgnorePointer(
                  child: Text(
                    '$rank',
                    style: TextStyle(
                      fontSize: watermarkSize,
                      fontWeight: FontWeight.w900,
                      height: 1.0,
                      color: p.textPrimary.withValues(alpha: 0.06),
                    ),
                  ),
                ),
              ),
              Padding(
                padding: EdgeInsets.symmetric(
                  horizontal: pad * 0.9,
                  vertical: (pad * 0.6).clamp(6.0, 22.0),
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                  children: [
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Container(
                          width: badgeDim,
                          height: badgeDim,
                          alignment: Alignment.center,
                          decoration: BoxDecoration(
                            color: badgeBg,
                            borderRadius: BorderRadius.circular(8),
                          ),
                          child: Text(
                            '$rank',
                            style: TextStyle(
                              color: badgeFg,
                              fontSize: badgeDim * 0.56,
                              fontWeight: FontWeight.w900,
                              height: 1.0,
                            ),
                          ),
                        ),
                        Text(
                          'TOP $rank',
                          style: TextStyle(
                            color: p.textSecondary,
                            fontSize: topLabelSize,
                            fontWeight: FontWeight.w700,
                            letterSpacing: 1.8,
                          ),
                        ),
                      ],
                    ),
                    Text(
                      item.name.toUpperCase(),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        color: p.textPrimary,
                        fontSize: nameSize,
                        fontWeight: FontWeight.w800,
                        letterSpacing: 0.5,
                        height: 1.1,
                      ),
                    ),
                    SizedBox(
                      width: double.infinity,
                      child: FittedBox(
                        fit: BoxFit.scaleDown,
                        alignment: Alignment.centerLeft,
                        child: SolariFlipText(
                          formatRupiah(item.salesOmset),
                          maxLines: 1,
                          overflow: TextOverflow.clip,
                          style: TextStyle(
                            color: numberColor,
                            fontSize: omsetSize,
                            fontWeight: FontWeight.w900,
                            letterSpacing: -0.4,
                            height: 1.0,
                          ),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
