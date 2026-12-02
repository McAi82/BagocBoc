// components/secretary/DemographicsPanel.tsx
//
// "Statistics & Demographics" view for the Secretary dashboard.
// Data: GET /web/dashboard/demographics  (DemographicsController@index)

import React, { useCallback, useEffect, useState } from "react";
import {
  Users,
  Home,
  UserCheck,
  Droplets,
  Zap,
  Briefcase,
  GraduationCap,
  Heart,
  Baby,
  MapPin,
  RefreshCw,
  Loader2,
  AlertCircle,
  Info,
} from "lucide-react";
import { api } from "../../api/apiClient";
import { API_CONFIG } from "../../api/config";

// ---------------------------------------------------------------
// types (mirror DemographicsController response)
// ---------------------------------------------------------------

interface Row {
  label: string;
  count: number;
  percent: number;
  group?: string;
}

interface Coverage {
  households: number;
  total: number;
  percent: number;
}

interface Demographics {
  as_of: string;
  overview: {
    population: number;
    households: number;
    households_with_members: number;
    avg_household_size: number;
    families: number;
    registered_voters: number;
    voting_age_population: number;
    registered_voters_percent: number;
  };
  sectors: {
    pwd: { count: number; percent: number; by_type: Row[] };
    seniors: { count: number; percent: number };
    solo_parents: { count: number; percent: number };
    four_ps: { households: number; beneficiaries: number };
    indigenous: { count: number; percent: number };
    indigent: {
      residents: number;
      households: number;
      non_indigent_households: number;
    };
    pregnant: number;
    lactating: number;
    osy: number;
    boarders: number;
  };
  livelihood: {
    labor_force: number;
    unemployed: number;
    unemployed_rate: number | null;
  };
  coverage: {
    households_with_census: number;
    households_total: number;
    safe_water: Coverage;
    sanitary_toilet: Coverage;
    electricity: Coverage;
  };
  distributions: {
    age: Row[];
    sex: Row[];
    civil_status: Row[];
    education: Row[];
    occupation: Row[];
    voters: Row[];
    water: Row[];
    toilet: Row[];
    garbage: Row[];
    tenure: Row[];
    structure: Row[];
    income: Row[];
    zones: {
      zone: string;
      population: number;
      households: number;
      seniors: number;
      pwd: number;
    }[];
  };
  notes: string[];
}

const n = (v: number | undefined | null) => (v ?? 0).toLocaleString();

// ---------------------------------------------------------------
// small building blocks
// ---------------------------------------------------------------

const TONES = {
  blue: {
    box: "bg-blue-100 dark:bg-blue-900/30",
    icon: "text-blue-600 dark:text-blue-400",
    bar: "bg-blue-500",
  },
  green: {
    box: "bg-green-100 dark:bg-green-900/30",
    icon: "text-green-600 dark:text-green-400",
    bar: "bg-green-500",
  },
  amber: {
    box: "bg-amber-100 dark:bg-amber-900/30",
    icon: "text-amber-600 dark:text-amber-400",
    bar: "bg-amber-500",
  },
  purple: {
    box: "bg-purple-100 dark:bg-purple-900/30",
    icon: "text-purple-600 dark:text-purple-400",
    bar: "bg-purple-500",
  },
  rose: {
    box: "bg-rose-100 dark:bg-rose-900/30",
    icon: "text-rose-600 dark:text-rose-400",
    bar: "bg-rose-500",
  },
} as const;
type Tone = keyof typeof TONES;

const StatCard: React.FC<{
  label: string;
  value: React.ReactNode;
  sub?: string;
  icon: React.ElementType;
  tone?: Tone;
}> = ({ label, value, sub, icon: Icon, tone = "blue" }) => (
  <div className="bg-theme-surface rounded-xl border border-theme p-4 shadow-sm">
    <div className="flex items-center justify-between gap-3">
      <div className="min-w-0">
        <p className="text-sm font-medium text-theme-textSecondary">{label}</p>
        <p className="text-2xl font-bold text-theme-text">{value}</p>
        {sub && (
          <p className="text-xs text-theme-textSecondary mt-0.5">{sub}</p>
        )}
      </div>
      <div className={`p-3 rounded-lg shrink-0 ${TONES[tone].box}`}>
        <Icon className={`w-6 h-6 ${TONES[tone].icon}`} />
      </div>
    </div>
  </div>
);

const MiniStat: React.FC<{
  label: string;
  value: React.ReactNode;
  sub?: string;
}> = ({ label, value, sub }) => (
  <div className="bg-theme-surface rounded-xl border border-theme p-3 shadow-sm">
    <p className="text-xs font-medium text-theme-textSecondary">{label}</p>
    <p className="text-xl font-bold text-theme-text">{value}</p>
    {sub && <p className="text-xs text-theme-textSecondary mt-0.5">{sub}</p>}
  </div>
);

const SectionTitle: React.FC<{ children: React.ReactNode }> = ({
  children,
}) => (
  <h2 className="text-sm font-semibold uppercase tracking-wide text-theme-textSecondary">
    {children}
  </h2>
);

const DistributionCard: React.FC<{
  title: string;
  icon: React.ElementType;
  rows: Row[];
  tone?: Tone;
  footer?: string;
}> = ({ title, icon: Icon, rows, tone = "blue", footer }) => {
  const max = Math.max(1, ...rows.map((r) => r.count));
  let lastGroup: string | undefined;

  return (
    <div className="bg-theme-surface rounded-xl border border-theme shadow-sm p-4">
      <div className="flex items-center gap-2 mb-3">
        <Icon className={`w-4 h-4 ${TONES[tone].icon}`} />
        <h3 className="text-sm font-semibold text-theme-text">{title}</h3>
      </div>

      {rows.length === 0 || rows.every((r) => r.count === 0) ? (
        <p className="text-sm text-theme-textSecondary py-4 text-center">
          No data recorded yet.
        </p>
      ) : (
        <div className="space-y-2.5">
          {rows.map((r) => {
            const showGroup = r.group && r.group !== lastGroup;
            lastGroup = r.group ?? lastGroup;
            return (
              <React.Fragment key={r.label}>
                {showGroup && (
                  <p className="text-[11px] font-semibold uppercase tracking-wide text-theme-textSecondary pt-1">
                    {r.group}
                  </p>
                )}
                <div>
                  <div className="flex items-baseline justify-between gap-2 text-sm">
                    <span className="text-theme-text truncate">{r.label}</span>
                    <span className="text-theme-textSecondary whitespace-nowrap">
                      <span className="font-semibold text-theme-text">
                        {n(r.count)}
                      </span>{" "}
                      · {r.percent}%
                    </span>
                  </div>
                  <div className="h-1.5 rounded-full bg-theme-background mt-1 overflow-hidden">
                    <div
                      className={`h-full rounded-full ${TONES[tone].bar}`}
                      style={{ width: `${(r.count / max) * 100}%` }}
                    />
                  </div>
                </div>
              </React.Fragment>
            );
          })}
        </div>
      )}

      {footer && (
        <p className="text-xs text-theme-textSecondary mt-3">{footer}</p>
      )}
    </div>
  );
};

const CoverageCard: React.FC<{
  title: string;
  icon: React.ElementType;
  data: Coverage;
  tone: Tone;
  unit: string;
}> = ({ title, icon: Icon, data, tone, unit }) => (
  <div className="bg-theme-surface rounded-xl border border-theme p-4 shadow-sm">
    <div className="flex items-center justify-between">
      <div>
        <p className="text-sm font-medium text-theme-textSecondary">{title}</p>
        <p className="text-2xl font-bold text-theme-text">
          {data.total > 0 ? `${data.percent}%` : "N/A"}
        </p>
      </div>
      <div className={`p-3 rounded-lg ${TONES[tone].box}`}>
        <Icon className={`w-6 h-6 ${TONES[tone].icon}`} />
      </div>
    </div>
    <div className="h-2 rounded-full bg-theme-background mt-3 overflow-hidden">
      <div
        className={`h-full rounded-full ${TONES[tone].bar}`}
        style={{ width: `${Math.min(100, data.percent)}%` }}
      />
    </div>
    <p className="text-xs text-theme-textSecondary mt-2">
      {n(data.households)} of {n(data.total)} {unit}
    </p>
  </div>
);

// ---------------------------------------------------------------
// panel
// ---------------------------------------------------------------

const DemographicsPanel: React.FC = () => {
  const [data, setData] = useState<Demographics | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(false);
  const [showNotes, setShowNotes] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    setError(false);
    try {
      const res = await api.get(API_CONFIG.endpoints.dashboard.demographics);
      const payload = res?.data?.data ?? res?.data;
      if (!payload?.overview) throw new Error("Unexpected response");
      setData(payload as Demographics);
    } catch (e) {
      console.error("Error loading demographics:", e);
      setError(true);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    load();
  }, [load]);

  if (loading && !data) {
    return (
      <div className="flex items-center justify-center h-64">
        <Loader2 className="w-8 h-8 animate-spin text-theme-primary" />
      </div>
    );
  }

  if (error || !data) {
    return (
      <div className="flex items-center justify-center h-64">
        <div className="text-center">
          <AlertCircle className="w-12 h-12 text-red-500 mx-auto mb-4" />
          <h3 className="text-lg font-semibold text-theme-text">
            Failed to load statistics
          </h3>
          <button
            onClick={load}
            className="mt-4 px-4 py-2 bg-theme-primary text-white rounded-lg hover:opacity-90 transition-colors"
          >
            Try Again
          </button>
        </div>
      </div>
    );
  }

  const { overview, sectors, livelihood, coverage, distributions } = data;
  const censusSub = `Based on ${n(coverage.households_with_census)} of ${n(coverage.households_total)} households with a census record`;

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
        <div>
          <h2 className="text-lg font-semibold text-theme-text">
            Statistics &amp; Demographics
          </h2>
          <p className="text-sm text-theme-textSecondary">
            Barangay-wide figures as of{" "}
            {new Date(data.as_of).toLocaleDateString("en-PH", {
              year: "numeric",
              month: "long",
              day: "numeric",
            })}
          </p>
        </div>
        <button
          onClick={load}
          disabled={loading}
          className="flex items-center gap-2 px-4 py-2 border border-theme rounded-lg hover:bg-theme-hover transition-colors text-theme-text disabled:opacity-60"
        >
          <RefreshCw
            className={`w-4 h-4 text-theme-textSecondary ${loading ? "animate-spin" : ""}`}
          />
          Refresh
        </button>
      </div>

      {/* General barangay statistics */}
      <div className="space-y-3">
        <SectionTitle>Barangay overview</SectionTitle>
        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          <StatCard
            label="Total Population"
            value={n(overview.population)}
            sub="Living residents"
            icon={Users}
            tone="blue"
          />
          <StatCard
            label="Total Households"
            value={n(overview.households)}
            sub={`Avg. size ${overview.avg_household_size} members`}
            icon={Home}
            tone="green"
          />
          <StatCard
            label="Total Families"
            value={n(overview.families)}
            sub="One family per household"
            icon={Heart}
            tone="rose"
          />
          <StatCard
            label="Registered Voters"
            value={n(overview.registered_voters)}
            sub={`${overview.registered_voters_percent}% of ${n(overview.voting_age_population)} aged 18+`}
            icon={UserCheck}
            tone="purple"
          />
        </div>
      </div>

      {/* Vulnerable & special sectors */}
      <div className="space-y-3">
        <SectionTitle>Vulnerable &amp; special sectors</SectionTitle>
        <div className="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-3">
          <MiniStat
            label="Persons with Disability"
            value={n(sectors.pwd.count)}
            sub={`${sectors.pwd.percent}% of population`}
          />
          <MiniStat
            label="Senior Citizens (60+)"
            value={n(sectors.seniors.count)}
            sub={`${sectors.seniors.percent}% of population`}
          />
          <MiniStat
            label="Solo Parents"
            value={n(sectors.solo_parents.count)}
            sub={`${sectors.solo_parents.percent}% of population`}
          />
          <MiniStat
            label="4Ps Households"
            value={n(sectors.four_ps.households)}
            sub={`${n(sectors.four_ps.beneficiaries)} beneficiaries`}
          />
          <MiniStat
            label="Indigenous Peoples"
            value={n(sectors.indigenous.count)}
            sub={`${sectors.indigenous.percent}% of population`}
          />
          <MiniStat
            label="Indigent Households"
            value={n(sectors.indigent.households)}
            sub={`${n(sectors.indigent.non_indigent_households)} non-indigent`}
          />
          <MiniStat label="Pregnant Women" value={n(sectors.pregnant)} />
          <MiniStat label="Lactating Mothers" value={n(sectors.lactating)} />
          <MiniStat
            label="Out-of-School Youth"
            value={n(sectors.osy)}
            sub="From household census"
          />
          <MiniStat label="Boarders" value={n(sectors.boarders)} />
        </div>
      </div>

      {/* Sanitation & utilities */}
      <div className="space-y-3">
        <SectionTitle>Household sanitation &amp; utility coverage</SectionTitle>
        <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
          <CoverageCard
            title="Safe Drinking Water"
            icon={Droplets}
            data={coverage.safe_water}
            tone="blue"
            unit="households with a census record"
          />
          <CoverageCard
            title="Sanitary Toilets"
            icon={Home}
            data={coverage.sanitary_toilet}
            tone="green"
            unit="households with a census record"
          />
          <CoverageCard
            title="With Electricity"
            icon={Zap}
            data={coverage.electricity}
            tone="amber"
            unit="households that answered"
          />
        </div>
        <p className="text-xs text-theme-textSecondary">{censusSub}</p>
      </div>

      {/* Employment */}
      <div className="space-y-3">
        <SectionTitle>Employment &amp; livelihood</SectionTitle>
        <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
          <div className="space-y-4">
            <StatCard
              label="Unemployment Rate"
              value={
                livelihood.unemployed_rate === null
                  ? "N/A"
                  : `${livelihood.unemployed_rate}%`
              }
              sub={`${n(livelihood.unemployed)} of ${n(livelihood.labor_force)} in labor force (15-64)`}
              icon={Briefcase}
              tone="amber"
            />
          </div>
          <div className="lg:col-span-2">
            <DistributionCard
              title="Occupation / Livelihood"
              icon={Briefcase}
              rows={distributions.occupation}
              tone="amber"
            />
          </div>
        </div>
      </div>

      {/* Demographic breakdowns */}
      <div className="space-y-3">
        <SectionTitle>Resident demographics</SectionTitle>
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <DistributionCard
            title="Age Group"
            icon={Baby}
            rows={distributions.age}
            tone="blue"
          />
          <div className="space-y-4">
            <DistributionCard
              title="Sex"
              icon={Users}
              rows={distributions.sex}
              tone="purple"
            />
            <DistributionCard
              title="Civil Status"
              icon={Heart}
              rows={distributions.civil_status}
              tone="rose"
            />
          </div>
          <DistributionCard
            title="Educational Attainment"
            icon={GraduationCap}
            rows={distributions.education}
            tone="green"
          />
          <div className="space-y-4">
            <DistributionCard
              title="Voter Status"
              icon={UserCheck}
              rows={distributions.voters}
              tone="purple"
            />
            <DistributionCard
              title="Persons with Disability by Type"
              icon={Users}
              rows={sectors.pwd.by_type}
              tone="rose"
              footer={`${n(sectors.pwd.count)} PWD in total`}
            />
          </div>
        </div>
      </div>

      {/* Household & environment */}
      <div className="space-y-3">
        <SectionTitle>Households &amp; environment</SectionTitle>
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-4">
          <DistributionCard
            title="Water Source"
            icon={Droplets}
            rows={distributions.water}
            tone="blue"
            footer={censusSub}
          />
          <DistributionCard
            title="Toilet Facility"
            icon={Home}
            rows={distributions.toilet}
            tone="green"
          />
          <DistributionCard
            title="Waste Management"
            icon={Home}
            rows={distributions.garbage}
            tone="amber"
          />
          <DistributionCard
            title="Housing Tenure"
            icon={Home}
            rows={distributions.tenure}
            tone="purple"
          />
          <DistributionCard
            title="Housing Structure"
            icon={Home}
            rows={distributions.structure}
            tone="rose"
          />
          <DistributionCard
            title="Monthly Household Income"
            icon={Briefcase}
            rows={distributions.income}
            tone="green"
          />
        </div>
      </div>

      {/* Zones */}
      <div className="space-y-3">
        <SectionTitle>By zone</SectionTitle>
        <div className="bg-theme-surface rounded-xl border border-theme shadow-sm overflow-x-auto">
          <table className="w-full text-sm">
            <thead className="bg-theme-background border-b border-theme">
              <tr className="text-left text-theme-textSecondary">
                <th className="px-4 py-3 font-medium">
                  <span className="inline-flex items-center gap-1.5">
                    <MapPin className="w-4 h-4" /> Zone
                  </span>
                </th>
                <th className="px-4 py-3 font-medium text-right">Population</th>
                <th className="px-4 py-3 font-medium text-right">Households</th>
                <th className="px-4 py-3 font-medium text-right">Seniors</th>
                <th className="px-4 py-3 font-medium text-right">PWD</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-theme">
              {distributions.zones.map((z) => (
                <tr key={z.zone} className="text-theme-text">
                  <td className="px-4 py-3 font-medium">{z.zone}</td>
                  <td className="px-4 py-3 text-right">{n(z.population)}</td>
                  <td className="px-4 py-3 text-right">{n(z.households)}</td>
                  <td className="px-4 py-3 text-right">{n(z.seniors)}</td>
                  <td className="px-4 py-3 text-right">{n(z.pwd)}</td>
                </tr>
              ))}
              {distributions.zones.length === 0 && (
                <tr>
                  <td
                    colSpan={5}
                    className="px-4 py-8 text-center text-theme-textSecondary"
                  >
                    No zone data yet.
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* How the numbers are computed */}
      <div className="bg-theme-surface rounded-xl border border-theme p-4">
        <button
          onClick={() => setShowNotes((v) => !v)}
          className="flex items-center gap-2 text-sm font-medium text-theme-textSecondary hover:text-theme-text"
        >
          <Info className="w-4 h-4" />
          {showNotes ? "Hide" : "Show"} how these numbers are computed
        </button>
        {showNotes && (
          <ul className="mt-3 space-y-1.5 text-xs text-theme-textSecondary list-disc pl-5">
            {data.notes.map((note) => (
              <li key={note}>{note}</li>
            ))}
          </ul>
        )}
      </div>
    </div>
  );
};

export default DemographicsPanel;