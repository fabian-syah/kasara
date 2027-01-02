import 'package:flutter_test/flutter_test.dart';
import 'package:kasara_tv/core/tokens.dart';
import 'package:kasara_tv/models/tv_models.dart';

void main() {
  group('cleanProductLabel', () {
    test('removes trademark symbols and normalizes iPhone casing', () {
      expect(cleanProductLabel('IPHONE™ 15 Pro Max'), 'iPhone 15 Pro Max');
      expect(cleanProductLabel('iphone\u2122  14  Plus'), 'iPhone 14 Plus');
      expect(cleanProductLabel('  Apple IPHONE 16  '), 'Apple iPhone 16');
      expect(cleanProductLabel('Samsung Galaxy S24™ Ultra'), 'Samsung Galaxy S24 Ultra');
      expect(cleanProductLabel('Redmi Note 13'), 'Redmi Note 13');
    });
  });

  group('formatRupiah', () {
    test('formats zero, positive, and negative values in Indonesian format', () {
      expect(formatRupiah(0), 'Rp 0');
      expect(formatRupiah(1250000), 'Rp 1.250.000');
      expect(formatRupiah(1250000.6), 'Rp 1.250.001');
      expect(formatRupiah(-500000), '-Rp 500.000');
      expect(formatRupiah(999), 'Rp 999');
    });
  });

  group('formatAxisCurrency', () {
    test('formats billions, millions, thousands, and small amounts consistently', () {
      expect(formatAxisCurrency(0), '0');
      expect(formatAxisCurrency(500), '500');
      expect(formatAxisCurrency(15000), '15rb');
      expect(formatAxisCurrency(2500000), '3jt');
      expect(formatAxisCurrency(10000000), '10jt');
      expect(formatAxisCurrency(1000000000), '1M');
      expect(formatAxisCurrency(1500000000), '1.5M');
      expect(formatAxisCurrency(-2000000), '-2jt');
    });
  });

  group('WIB (UTC+7) helpers and 05:00 business-date boundary', () {
    test('businessDateWib splits strictly at 04:59 vs 05:00 WIB regardless of input timezone', () {
      // 2026-12-28 04:59:59 WIB == 2026-12-27 21:59:59 UTC
      final beforeCutoffUtc = DateTime.utc(2026, 12, 27, 21, 59, 59);
      // 2026-12-28 05:00:00 WIB == 2026-12-27 22:00:00 UTC
      final atCutoffUtc = DateTime.utc(2026, 12, 27, 22, 0, 0);

      expect(businessDateWib(beforeCutoffUtc), '2026-12-27');
      expect(businessDateWib(atCutoffUtc), '2026-12-28');

      // Also verify using .toLocal() produces the exact same WIB business date.
      expect(businessDateWib(beforeCutoffUtc.toLocal()), '2026-12-27');
      expect(businessDateWib(atCutoffUtc.toLocal()), '2026-12-28');
    });

    test('formatClockWib and formatTimeHmWib format strictly in UTC+7', () {
      final sampleUtc = DateTime.utc(2026, 12, 27, 21, 59, 5);
      expect(formatClockWib(sampleUtc), '04:59:05 WIB');
      expect(formatTimeHmWib(sampleUtc), '04:59 WIB');
      expect(formatClockWib(sampleUtc.toLocal()), '04:59:05 WIB');
    });

    test('formatBusinessDateId and formatMonthId format Indonesian labels', () {
      expect(formatBusinessDateId('2026-12-28'), '28 Desember 2026');
      expect(formatMonthId('2026-12'), 'Desember 2026');
      expect(formatBusinessDateId(null), '');
      expect(formatMonthId(''), '');
    });
  });

  group('Model JSON parsing', () {
    test('parses TvDashboardPayload and round-trips toJson', () {
      final json = <String, dynamic>{
        'period': 'today',
        'chart_mode': 'hourly',
        'business_date': '2026-12-28',
        'month': '2026-12',
        'metric': 'sales_omset',
        'total_omset': '15500000.5',
        'total_omset_bersih': 15000000,
        'total_transactions': 12,
        'total_units': 18,
        'podium': [
          {
            'id': 1,
            'name': 'Kasara Pusat',
            'sales_omset': 8000000,
            'omset_bersih': 7800000,
            'transaction_count': 6,
            'rank': 1,
          },
        ],
        'top_3': [
          {
            'id': 1,
            'name': 'Kasara Pusat',
            'sales_omset': 8000000,
            'omset_bersih': 7800000,
            'transaction_count': 6,
            'rank': 1,
          },
        ],
        'hourly': [
          {
            'hour': '10:00',
            'sales_omset': 2500000,
            'omset_bersih': 2500000,
          },
        ],
        'categories': [
          {
            'label': 'iPhone Baru',
            'brand_group': 'Apple',
            'condition': 'new',
            'units': 10,
          },
        ],
        'best_sellers': [
          {'name': 'IPHONE™ 15 Pro', 'units': 5},
        ],
        'ranking': [
          {
            'id': 1,
            'name': 'Kasara Pusat',
            'sales_omset': 8000000,
            'omset_bersih': 7800000,
            'transaction_count': 6,
            'rank': 1,
          },
        ],
        'ranking_page_size': 20,
        'ranking_total_pages': 1,
        'generated_at': '2026-12-28T05:10:00Z',
      };

      final payload = TvDashboardPayload.fromJson(json);
      expect(payload.period, 'today');
      expect(payload.businessDate, '2026-12-28');
      expect(payload.totalOmset, 15500000.5);
      expect(payload.totalTransactions, 12);
      expect(payload.podium.single.name, 'Kasara Pusat');
      expect(payload.bestSellers.single.name, 'IPHONE™ 15 Pro');
      expect(payload.categories.single.units, 10);

      final roundTripped = TvDashboardPayload.fromJson(payload.toJson());
      expect(roundTripped.totalOmset, payload.totalOmset);
      expect(roundTripped.ranking.single.rank, 1);
      expect(roundTripped.generatedAt, '2026-12-28T05:10:00Z');
    });

    test('parses SecondaryMenuPayload for all 4 menus', () {
      final monthly = SecondaryMenuPayload.fromJson({
        'menu': 'monthly_omset',
        'period': 'current',
        'month': '2026-12',
        'start_date': '2026-12-01',
        'end_date': '2026-12-31',
        'data': {
          'total_omset': 50000000,
          'total_omset_bersih': 48000000,
          'daily': [
            {
              'date': '2026-12-01',
              'sales_omset': 1500000,
              'omset_bersih': 1400000,
              'transaction_count': 3,
            },
          ],
        },
      });
      expect(monthly.monthlyOmset, isNotNull);
      expect(monthly.monthlyOmset!.totalOmset, 50000000);
      expect(monthly.monthlyOmset!.daily.single.date, '2026-12-01');

      final bestProduct = SecondaryMenuPayload.fromJson({
        'menu': 'best_product',
        'period': 'current',
        'month': '2026-12',
        'start_date': '2026-12-01',
        'end_date': '2026-12-31',
        'data': [
          {
            'rank': 1,
            'name': 'iPhone™ 15',
            'brand': 'Apple',
            'condition': 'new',
            'units': 24,
          },
        ],
      });
      expect(bestProduct.bestProducts, hasLength(1));
      expect(bestProduct.bestProducts!.single.name, 'iPhone™ 15');

      final angkatBarang = SecondaryMenuPayload.fromJson({
        'menu': 'angkat_barang',
        'period': 'previous',
        'month': '2026-11',
        'start_date': '2026-11-01',
        'end_date': '2026-11-30',
        'data': {
          'total_count': 4,
          'total_amount': 12000000,
          'branches': [
            {
              'branch_id': 7,
              'branch_name': 'Kasara Bekasi',
              'ab_count': 4,
              'ab_amount': 12000000,
            },
          ],
        },
      });
      expect(angkatBarang.angkatBarang, isNotNull);
      expect(angkatBarang.angkatBarang!.totalCount, 4);
      expect(angkatBarang.angkatBarang!.branches.single.branchName, 'Kasara Bekasi');

      final branchSummary = SecondaryMenuPayload.fromJson({
        'menu': 'branch_summary',
        'period': 'current',
        'month': '2026-12',
        'start_date': '2026-12-01',
        'end_date': '2026-12-31',
        'data': [
          {
            'id': 3,
            'name': 'Kasara Depok',
            'rank': 1,
            'sales_omset': 25000000,
            'omset_bersih': 24000000,
            'transaction_count': 15,
            'unit_count': 19,
            'refund_amount': 500000,
            'ab_amount': 500000,
          },
        ],
      });
      expect(branchSummary.branchSummary, hasLength(1));
      expect(branchSummary.branchSummary!.single.unitCount, 19);
    });
  });
}
