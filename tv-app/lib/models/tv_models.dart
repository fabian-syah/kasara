// Data models for Kasara TV Dashboard API responses and local cache.

double _toDouble(dynamic value) {
  if (value == null) return 0;
  if (value is num) return value.toDouble();
  return double.tryParse(value.toString()) ?? 0;
}

int _toInt(dynamic value) {
  if (value == null) return 0;
  if (value is num) return value.toInt();
  return int.tryParse(value.toString()) ?? 0;
}

class CachedEntry<T> {
  const CachedEntry({
    required this.data,
    required this.savedAt,
  });

  final T data;
  final DateTime savedAt;

  Map<String, dynamic> toJson(Object? Function(T value) encodeData) {
    return <String, dynamic>{
      'data': encodeData(data),
      'savedAt': savedAt.toUtc().toIso8601String(),
    };
  }
}

class TvPairingSession {
  const TvPairingSession({
    required this.pairingCode,
    required this.pairingSecret,
    required this.activationUrl,
    required this.expiresAt,
    this.platform = 'flutter',
    this.pollIntervalSeconds = 3,
  });

  final String pairingCode;
  final String pairingSecret;
  final String activationUrl;
  final DateTime expiresAt;
  final String platform;
  final int pollIntervalSeconds;

  factory TvPairingSession.fromJson(Map<String, dynamic> json) {
    final expiresRaw = json['expires_at']?.toString() ?? '';
    return TvPairingSession(
      pairingCode: (json['pairing_code'] ?? '').toString(),
      pairingSecret: (json['pairing_secret'] ?? '').toString(),
      activationUrl: (json['activation_url'] ?? '').toString(),
      expiresAt: DateTime.tryParse(expiresRaw) ??
          DateTime.now().toUtc().add(const Duration(minutes: 5)),
      platform: (json['platform'] ?? 'flutter').toString(),
      pollIntervalSeconds: json['poll_interval_seconds'] == null
          ? 3
          : _toInt(json['poll_interval_seconds']),
    );
  }
}

class TvPairingPollResult {
  const TvPairingPollResult({
    required this.status,
    this.token,
    this.deviceId,
    this.name,
    this.branchId,
    this.heartbeatIntervalSeconds = 30,
  });

  final String status; // 'pending' | 'approved'
  final String? token;
  final int? deviceId;
  final String? name;
  final int? branchId;
  final int heartbeatIntervalSeconds;

  bool get isApproved => status == 'approved' && (token?.isNotEmpty ?? false);

  factory TvPairingPollResult.fromJson(Map<String, dynamic> json) {
    return TvPairingPollResult(
      status: (json['status'] ?? 'pending').toString(),
      token: json['token']?.toString(),
      deviceId: json['device_id'] == null ? null : _toInt(json['device_id']),
      name: json['name']?.toString(),
      branchId: json['branch_id'] == null ? null : _toInt(json['branch_id']),
      heartbeatIntervalSeconds: json['heartbeat_interval_seconds'] == null
          ? 30
          : _toInt(json['heartbeat_interval_seconds']),
    );
  }
}

class BranchRank {
  const BranchRank({
    required this.id,
    required this.name,
    required this.salesOmset,
    required this.omsetBersih,
    required this.transactionCount,
    required this.rank,
  });

  final int id;
  final String name;
  final double salesOmset;
  final double omsetBersih;
  final int transactionCount;
  final int rank;

  factory BranchRank.fromJson(Map<String, dynamic> json) {
    return BranchRank(
      id: _toInt(json['id']),
      name: (json['name'] ?? '').toString(),
      salesOmset: _toDouble(json['sales_omset']),
      omsetBersih: _toDouble(json['omset_bersih']),
      transactionCount: _toInt(json['transaction_count']),
      rank: _toInt(json['rank']),
    );
  }

  Map<String, dynamic> toJson() => <String, dynamic>{
        'id': id,
        'name': name,
        'sales_omset': salesOmset,
        'omset_bersih': omsetBersih,
        'transaction_count': transactionCount,
        'rank': rank,
      };
}

class HourlyPoint {
  const HourlyPoint({
    required this.hour,
    required this.salesOmset,
    required this.omsetBersih,
    this.date,
  });

  final String hour;
  final String? date;
  final double salesOmset;
  final double omsetBersih;

  factory HourlyPoint.fromJson(Map<String, dynamic> json) {
    return HourlyPoint(
      hour: (json['hour'] ?? '').toString(),
      date: json['date']?.toString(),
      salesOmset: _toDouble(json['sales_omset']),
      omsetBersih: _toDouble(json['omset_bersih']),
    );
  }

  Map<String, dynamic> toJson() => <String, dynamic>{
        'hour': hour,
        if (date != null) 'date': date,
        'sales_omset': salesOmset,
        'omset_bersih': omsetBersih,
      };
}

class CategoryUnit {
  const CategoryUnit({
    required this.label,
    required this.brandGroup,
    required this.condition,
    required this.units,
  });

  final String label;
  final String brandGroup;
  final String condition;
  final int units;

  factory CategoryUnit.fromJson(Map<String, dynamic> json) {
    return CategoryUnit(
      label: (json['label'] ?? '').toString(),
      brandGroup: (json['brand_group'] ?? '').toString(),
      condition: (json['condition'] ?? '').toString(),
      units: _toInt(json['units']),
    );
  }

  Map<String, dynamic> toJson() => <String, dynamic>{
        'label': label,
        'brand_group': brandGroup,
        'condition': condition,
        'units': units,
      };
}

class BestSellerItem {
  const BestSellerItem({
    required this.name,
    required this.units,
  });

  final String name;
  final int units;

  factory BestSellerItem.fromJson(Map<String, dynamic> json) {
    return BestSellerItem(
      name: (json['name'] ?? '').toString(),
      units: _toInt(json['units']),
    );
  }

  Map<String, dynamic> toJson() => <String, dynamic>{
        'name': name,
        'units': units,
      };
}

class TvDashboardPayload {
  const TvDashboardPayload({
    required this.period,
    required this.chartMode,
    required this.businessDate,
    this.month,
    this.startDate,
    this.endDate,
    required this.metric,
    required this.totalOmset,
    required this.totalOmsetBersih,
    required this.totalTransactions,
    required this.totalUnits,
    required this.podium,
    required this.top3,
    required this.hourly,
    required this.categories,
    required this.bestSellers,
    required this.ranking,
    required this.rankingPageSize,
    required this.rankingTotalPages,
    this.generatedAt,
  });

  final String period;
  final String chartMode;
  final String businessDate;
  final String? month;
  final String? startDate;
  final String? endDate;
  final String metric;
  final double totalOmset;
  final double totalOmsetBersih;
  final int totalTransactions;
  final int totalUnits;
  final List<BranchRank> podium;
  final List<BranchRank> top3;
  final List<HourlyPoint> hourly;
  final List<CategoryUnit> categories;
  final List<BestSellerItem> bestSellers;
  final List<BranchRank> ranking;
  final int rankingPageSize;
  final int rankingTotalPages;
  final String? generatedAt;

  factory TvDashboardPayload.fromJson(Map<String, dynamic> json) {
    List<T> parseList<T>(dynamic raw, T Function(Map<String, dynamic>) fn) {
      if (raw is! List) return const [];
      return raw
          .whereType<Map>()
          .map((e) => fn(Map<String, dynamic>.from(e)))
          .toList(growable: false);
    }

    return TvDashboardPayload(
      period: (json['period'] ?? 'today').toString(),
      chartMode: (json['chart_mode'] ?? 'hourly').toString(),
      businessDate: (json['business_date'] ?? '').toString(),
      month: json['month']?.toString(),
      startDate: json['start_date']?.toString(),
      endDate: json['end_date']?.toString(),
      metric: (json['metric'] ?? 'sales_omset').toString(),
      totalOmset: _toDouble(json['total_omset']),
      totalOmsetBersih: _toDouble(json['total_omset_bersih']),
      totalTransactions: _toInt(json['total_transactions']),
      totalUnits: _toInt(json['total_units']),
      podium: parseList(json['podium'], BranchRank.fromJson),
      top3: parseList(json['top_3'], BranchRank.fromJson),
      hourly: parseList(json['hourly'], HourlyPoint.fromJson),
      categories: parseList(json['categories'], CategoryUnit.fromJson),
      bestSellers: parseList(json['best_sellers'], BestSellerItem.fromJson),
      ranking: parseList(json['ranking'], BranchRank.fromJson),
      rankingPageSize: json['ranking_page_size'] == null
          ? 20
          : _toInt(json['ranking_page_size']),
      rankingTotalPages: json['ranking_total_pages'] == null
          ? 1
          : _toInt(json['ranking_total_pages']),
      generatedAt: json['generated_at']?.toString(),
    );
  }

  Map<String, dynamic> toJson() => <String, dynamic>{
        'period': period,
        'chart_mode': chartMode,
        'business_date': businessDate,
        if (month != null) 'month': month,
        if (startDate != null) 'start_date': startDate,
        if (endDate != null) 'end_date': endDate,
        'metric': metric,
        'total_omset': totalOmset,
        'total_omset_bersih': totalOmsetBersih,
        'total_transactions': totalTransactions,
        'total_units': totalUnits,
        'podium': podium.map((e) => e.toJson()).toList(growable: false),
        'top_3': top3.map((e) => e.toJson()).toList(growable: false),
        'hourly': hourly.map((e) => e.toJson()).toList(growable: false),
        'categories': categories.map((e) => e.toJson()).toList(growable: false),
        'best_sellers':
            bestSellers.map((e) => e.toJson()).toList(growable: false),
        'ranking': ranking.map((e) => e.toJson()).toList(growable: false),
        'ranking_page_size': rankingPageSize,
        'ranking_total_pages': rankingTotalPages,
        if (generatedAt != null) 'generated_at': generatedAt,
      };
}

class MonthlyOmsetDay {
  const MonthlyOmsetDay({
    required this.date,
    required this.salesOmset,
    required this.omsetBersih,
    required this.transactionCount,
  });

  final String date;
  final double salesOmset;
  final double omsetBersih;
  final int transactionCount;

  factory MonthlyOmsetDay.fromJson(Map<String, dynamic> json) {
    return MonthlyOmsetDay(
      date: (json['date'] ?? '').toString(),
      salesOmset: _toDouble(json['sales_omset']),
      omsetBersih: _toDouble(json['omset_bersih']),
      transactionCount: _toInt(json['transaction_count']),
    );
  }
}

class MonthlyOmsetData {
  const MonthlyOmsetData({
    required this.totalOmset,
    required this.totalOmsetBersih,
    required this.daily,
  });

  final double totalOmset;
  final double totalOmsetBersih;
  final List<MonthlyOmsetDay> daily;

  factory MonthlyOmsetData.fromJson(Map<String, dynamic> json) {
    final rawDaily = json['daily'];
    final daily = rawDaily is List
        ? rawDaily
            .whereType<Map>()
            .map((e) =>
                MonthlyOmsetDay.fromJson(Map<String, dynamic>.from(e)))
            .toList(growable: false)
        : const <MonthlyOmsetDay>[];
    return MonthlyOmsetData(
      totalOmset: _toDouble(json['total_omset']),
      totalOmsetBersih: _toDouble(json['total_omset_bersih']),
      daily: daily,
    );
  }
}

class BestProductItem {
  const BestProductItem({
    required this.rank,
    required this.name,
    required this.brand,
    required this.condition,
    required this.units,
  });

  final int rank;
  final String name;
  final String brand;
  final String condition;
  final int units;

  factory BestProductItem.fromJson(Map<String, dynamic> json) {
    return BestProductItem(
      rank: _toInt(json['rank']),
      name: (json['name'] ?? '').toString(),
      brand: (json['brand'] ?? '').toString(),
      condition: (json['condition'] ?? '').toString(),
      units: _toInt(json['units']),
    );
  }
}

class AngkatBarangBranch {
  const AngkatBarangBranch({
    required this.branchId,
    required this.branchName,
    required this.abCount,
    required this.abAmount,
  });

  final int branchId;
  final String branchName;
  final int abCount;
  final double abAmount;

  factory AngkatBarangBranch.fromJson(Map<String, dynamic> json) {
    return AngkatBarangBranch(
      branchId: _toInt(json['branch_id']),
      branchName: (json['branch_name'] ?? '').toString(),
      abCount: _toInt(json['ab_count']),
      abAmount: _toDouble(json['ab_amount']),
    );
  }
}

class AngkatBarangData {
  const AngkatBarangData({
    required this.totalCount,
    required this.totalAmount,
    required this.branches,
  });

  final int totalCount;
  final double totalAmount;
  final List<AngkatBarangBranch> branches;

  factory AngkatBarangData.fromJson(Map<String, dynamic> json) {
    final raw = json['branches'];
    final branches = raw is List
        ? raw
            .whereType<Map>()
            .map((e) =>
                AngkatBarangBranch.fromJson(Map<String, dynamic>.from(e)))
            .toList(growable: false)
        : const <AngkatBarangBranch>[];
    return AngkatBarangData(
      totalCount: _toInt(json['total_count']),
      totalAmount: _toDouble(json['total_amount']),
      branches: branches,
    );
  }
}

class BranchSummaryItem {
  const BranchSummaryItem({
    required this.id,
    required this.name,
    required this.rank,
    required this.salesOmset,
    required this.omsetBersih,
    required this.transactionCount,
    required this.unitCount,
    required this.refundAmount,
    required this.abAmount,
  });

  final int id;
  final String name;
  final int rank;
  final double salesOmset;
  final double omsetBersih;
  final int transactionCount;
  final int unitCount;
  final double refundAmount;
  final double abAmount;

  factory BranchSummaryItem.fromJson(Map<String, dynamic> json) {
    return BranchSummaryItem(
      id: _toInt(json['id']),
      name: (json['name'] ?? '').toString(),
      rank: _toInt(json['rank']),
      salesOmset: _toDouble(json['sales_omset']),
      omsetBersih: _toDouble(json['omset_bersih']),
      transactionCount: _toInt(json['transaction_count']),
      unitCount: _toInt(json['unit_count']),
      refundAmount: _toDouble(json['refund_amount']),
      abAmount: _toDouble(json['ab_amount']),
    );
  }
}

/// Secondary menu response wrapper for:
/// `monthly_omset`, `best_product`, `angkat_barang`, `branch_summary`.
class SecondaryMenuPayload {
  const SecondaryMenuPayload({
    required this.menu,
    required this.period,
    required this.month,
    required this.startDate,
    required this.endDate,
    required this.rawJson,
    this.monthlyOmset,
    this.bestProducts,
    this.angkatBarang,
    this.branchSummary,
    this.generatedAt,
  });

  final String menu;
  final String period;
  final String month;
  final String startDate;
  final String endDate;
  final Map<String, dynamic> rawJson;
  final MonthlyOmsetData? monthlyOmset;
  final List<BestProductItem>? bestProducts;
  final AngkatBarangData? angkatBarang;
  final List<BranchSummaryItem>? branchSummary;
  final String? generatedAt;

  factory SecondaryMenuPayload.fromJson(Map<String, dynamic> json) {
    final menu = (json['menu'] ?? '').toString();
    final data = json['data'];

    MonthlyOmsetData? monthlyOmset;
    List<BestProductItem>? bestProducts;
    AngkatBarangData? angkatBarang;
    List<BranchSummaryItem>? branchSummary;

    if (menu == 'monthly_omset' && data is Map) {
      monthlyOmset = MonthlyOmsetData.fromJson(Map<String, dynamic>.from(data));
    } else if (menu == 'best_product' && data is List) {
      bestProducts = data
          .whereType<Map>()
          .map((e) => BestProductItem.fromJson(Map<String, dynamic>.from(e)))
          .toList(growable: false);
    } else if (menu == 'angkat_barang' && data is Map) {
      angkatBarang = AngkatBarangData.fromJson(Map<String, dynamic>.from(data));
    } else if (menu == 'branch_summary' && data is List) {
      branchSummary = data
          .whereType<Map>()
          .map((e) => BranchSummaryItem.fromJson(Map<String, dynamic>.from(e)))
          .toList(growable: false);
    }

    return SecondaryMenuPayload(
      menu: menu,
      period: (json['period'] ?? 'current').toString(),
      month: (json['month'] ?? '').toString(),
      startDate: (json['start_date'] ?? '').toString(),
      endDate: (json['end_date'] ?? '').toString(),
      rawJson: json,
      monthlyOmset: monthlyOmset,
      bestProducts: bestProducts,
      angkatBarang: angkatBarang,
      branchSummary: branchSummary,
      generatedAt: json['generated_at']?.toString(),
    );
  }

  Map<String, dynamic> toJson() => rawJson;
}
