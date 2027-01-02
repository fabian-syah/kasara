import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kasara_tv/core/tokens.dart';
import 'package:kasara_tv/models/tv_models.dart';
import 'package:kasara_tv/screens/main_dashboard_screen.dart';

TvDashboardPayload _buildEmptyDashboard() {
  return const TvDashboardPayload(
    period: 'today',
    chartMode: 'hourly',
    businessDate: '2026-12-28',
    month: '2026-12',
    metric: 'sales_omset',
    totalOmset: 0,
    totalOmsetBersih: 0,
    totalTransactions: 0,
    totalUnits: 0,
    podium: [],
    top3: [],
    hourly: [],
    categories: [],
    bestSellers: [],
    ranking: [],
    rankingPageSize: 20,
    rankingTotalPages: 1,
  );
}

TvDashboardPayload _buildPopulatedDashboard() {
  final branches = List<BranchRank>.generate(
    25,
    (i) => BranchRank(
      id: i + 1,
      name: 'Kasara Cabang ${i + 1}',
      salesOmset: (25 - i) * 1500000,
      omsetBersih: (25 - i) * 1450000,
      transactionCount: 25 - i,
      rank: i + 1,
    ),
  );
  return TvDashboardPayload(
    period: 'today',
    chartMode: 'hourly',
    businessDate: '2026-12-28',
    month: '2026-12',
    metric: 'sales_omset',
    totalOmset: 487500000,
    totalOmsetBersih: 470000000,
    totalTransactions: 325,
    totalUnits: 380,
    podium: branches.take(3).toList(),
    top3: branches.take(3).toList(),
    hourly: const [
      HourlyPoint(hour: '09:00', salesOmset: 12000000, omsetBersih: 12000000),
      HourlyPoint(hour: '10:00', salesOmset: 25000000, omsetBersih: 24000000),
      HourlyPoint(hour: '11:00', salesOmset: 19000000, omsetBersih: 18500000),
    ],
    categories: const [
      CategoryUnit(label: 'iPhone Baru', brandGroup: 'Apple', condition: 'new', units: 200),
      CategoryUnit(label: 'iPhone Second', brandGroup: 'Apple', condition: 'second', units: 120),
      CategoryUnit(label: 'Android', brandGroup: 'Android', condition: 'new', units: 60),
    ],
    bestSellers: const [
      BestSellerItem(name: 'IPHONE™ 15 Pro Max', units: 42),
      BestSellerItem(name: 'iphone 14', units: 31),
      BestSellerItem(name: 'Samsung S24 Ultra', units: 18),
      BestSellerItem(name: 'iPhone 13', units: 15),
      BestSellerItem(name: 'Redmi Note 13', units: 12),
    ],
    ranking: branches,
    rankingPageSize: 20,
    rankingTotalPages: 2,
  );
}

Widget _wrapForSize(Size size, TvDashboardPayload dashboard) {
  return MediaQuery(
    data: MediaQueryData(
      size: size,
      disableAnimations: true,
    ),
    child: Directionality(
      textDirection: TextDirection.ltr,
      child: Container(
        color: TvPalette.dark.bgCanvas,
        width: size.width,
        height: size.height,
        padding: EdgeInsets.symmetric(
          horizontal: TvSpacing.safeX(size),
          vertical: TvSpacing.safeY(size),
        ),
        child: MainDashboardScreen(
          dashboard: dashboard,
          mainPeriod: 'today',
          palette: TvPalette.dark,
        ),
      ),
    ),
  );
}

void main() {
  for (final size in [const Size(1920, 1080), const Size(1280, 720)]) {
    final label = '${size.width.toInt()}x${size.height.toInt()}';

    testWidgets('renders empty-day podium at $label with zero overflow', (tester) async {
      await tester.binding.setSurfaceSize(size);
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(_wrapForSize(size, _buildEmptyDashboard()));
      await tester.pump(const Duration(milliseconds: 200));

      expect(tester.takeException(), isNull);
      expect(find.text('Belum ada transaksi hari ini'), findsOneWidget);
    });

    testWidgets('renders populated dashboard at $label with zero overflow', (tester) async {
      await tester.binding.setSurfaceSize(size);
      addTearDown(() => tester.binding.setSurfaceSize(null));

      await tester.pumpWidget(_wrapForSize(size, _buildPopulatedDashboard()));
      await tester.pump(const Duration(milliseconds: 200));

      expect(tester.takeException(), isNull);
      expect(find.text('iPhone 15 Pro Max'), findsOneWidget);
      expect(find.text('KASARA CABANG 1'), findsWidgets);
    });
  }
}
