import React, { useState, useEffect, useCallback } from 'react';
import api, { downloadFile } from '../../api/axios';
import {
  FileDown,
  FileSpreadsheet,
  Download,
  Trophy,
  Filter,
  Users,
  Award,
  CheckCircle2,
  Clock,
  Phone,
  Building2,
  MapPin,
  SlidersHorizontal
} from 'lucide-react';

const PRESET_LIMITS = [
  { label: 'Top 10', value: '10' },
  { label: 'Top 20', value: '20' },
  { label: 'Top 50', value: '50' },
  { label: 'Top 100', value: '100' },
  { label: 'Top 200', value: '200' },
  { label: 'Top 500', value: '500' },
  { label: 'All', value: '' },
];

export default function ResultExport() {
  const [exams, setExams] = useState([]);
  const [zones, setZones] = useState([]);
  const [centers, setCenters] = useState([]);

  const [selectedExamId, setSelectedExamId] = useState('');
  const [selectedZoneId, setSelectedZoneId] = useState('');
  const [selectedCenterId, setSelectedCenterId] = useState('');
  const [statusFilter, setStatusFilter] = useState('all');
  const [limitMode, setLimitMode] = useState('50'); // '', '10', '20', '50', '100', '200', '500', or 'custom'
  const [customLimit, setCustomLimit] = useState('');

  const [preview, setPreview] = useState(null);
  const [loading, setLoading] = useState(false);
  const [downloadingFormat, setDownloadingFormat] = useState('');
  const [error, setError] = useState('');

  const effectiveLimit = limitMode === 'custom' ? customLimit.trim() : limitMode;

  useEffect(() => {
    const loadInitial = async () => {
      try {
        const [examsRes, zonesRes, centersRes] = await Promise.all([
          api.get('/admin/exams?per_page=100'),
          api.get('/admin/zones'),
          api.get('/admin/centers'),
        ]);

        if (examsRes.data?.success) {
          const list = examsRes.data.data?.data || [];
          setExams(list);
          if (list.length > 0) {
            const preferred = list.find((e) => e.code === 'NME-26') || list[0];
            setSelectedExamId(String(preferred.id));
          }
        }
        if (zonesRes.data?.success) {
          setZones(zonesRes.data.data || []);
        }
        if (centersRes.data?.success) {
          setCenters(centersRes.data.data || []);
        }
      } catch (e) {
        setError('Failed to load examinations or filter options.');
      }
    };
    loadInitial();
  }, []);

  const buildQueryParams = useCallback(
    (extra = {}) => {
      const params = new URLSearchParams();
      if (selectedExamId) params.set('exam_id', selectedExamId);
      if (effectiveLimit && Number(effectiveLimit) > 0) {
        params.set('limit', String(Math.floor(Number(effectiveLimit))));
      }
      if (selectedZoneId) params.set('zone_id', selectedZoneId);
      if (selectedCenterId) params.set('center_id', selectedCenterId);
      if (statusFilter && statusFilter !== 'all') params.set('status', statusFilter);
      Object.entries(extra).forEach(([k, v]) => {
        if (v !== undefined && v !== null && v !== '') params.set(k, String(v));
      });
      return params.toString();
    },
    [selectedExamId, effectiveLimit, selectedZoneId, selectedCenterId, statusFilter]
  );

  const fetchPreview = useCallback(async () => {
    if (!selectedExamId) return;
    if (limitMode === 'custom' && (!customLimit.trim() || Number(customLimit) < 1)) {
      return;
    }

    setLoading(true);
    setError('');
    try {
      const qs = buildQueryParams();
      const res = await api.get(`/admin/results/export-preview?${qs}`);
      if (res.data?.success) {
        setPreview(res.data.data);
      }
    } catch (e) {
      setError(e.response?.data?.message || 'Failed to load result export preview.');
    } finally {
      setLoading(false);
    }
  }, [selectedExamId, limitMode, customLimit, buildQueryParams]);

  useEffect(() => {
    const timer = setTimeout(() => {
      fetchPreview();
    }, 200);
    return () => clearTimeout(timer);
  }, [fetchPreview]);

  const handleDownload = async (format) => {
    if (!selectedExamId) return;
    if (limitMode === 'custom' && (!customLimit.trim() || Number(customLimit) < 1)) {
      setError('Please enter a valid number for custom Top N (minimum 1).');
      return;
    }

    setDownloadingFormat(format);
    setError('');
    try {
      const qs = buildQueryParams({ format });
      const selectedExam = exams.find((e) => String(e.id) === String(selectedExamId));
      const codeSlug = (selectedExam?.code || `exam_${selectedExamId}`).toLowerCase().replace(/[^a-z0-9_-]+/g, '_');
      const topTag = effectiveLimit ? `top_${Math.floor(Number(effectiveLimit))}` : 'all';
      const filename = `merit_list_${codeSlug}_${topTag}.${format}`;
      await downloadFile(`/admin/results/export?${qs}`, filename);
    } catch (e) {
      setError('Export download failed. Please try again.');
    } finally {
      setDownloadingFormat('');
    }
  };

  const filteredCenters = selectedZoneId
    ? centers.filter((c) => String(c.zone_id) === String(selectedZoneId))
    : centers;

  const summary = preview?.summary || {};
  const previewRows = preview?.preview_rows || [];
  const selectedLabel = effectiveLimit ? `Top ${Math.floor(Number(effectiveLimit))}` : 'All Candidates';

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
          <h1 className="text-2xl font-extrabold text-slate-900 tracking-tight flex items-center gap-2.5">
            <FileDown className="w-6 h-6 text-blue-600" />
            <span>Result Export Center</span>
          </h1>
          <p className="text-xs text-slate-500 mt-1">
            Select an examination and export Top 10, Top 50, Top 100, or any custom merit slice with complete student details.
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2.5">
          <button
            type="button"
            onClick={() => handleDownload('xlsx')}
            disabled={!selectedExamId || downloadingFormat !== '' || (summary.export_count || 0) === 0}
            className="inline-flex items-center gap-2 px-4 py-2.5 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-bold uppercase tracking-wider shadow-sm transition-colors cursor-pointer disabled:opacity-50"
          >
            <FileSpreadsheet className="w-4 h-4" />
            <span>
              {downloadingFormat === 'xlsx'
                ? 'Preparing Excel...'
                : `Download Excel (.xlsx) — ${selectedLabel}`}
            </span>
          </button>

          <button
            type="button"
            onClick={() => handleDownload('csv')}
            disabled={!selectedExamId || downloadingFormat !== '' || (summary.export_count || 0) === 0}
            className="inline-flex items-center gap-2 px-4 py-2.5 bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs font-bold uppercase tracking-wider shadow-sm transition-colors cursor-pointer disabled:opacity-50"
          >
            <Download className="w-4 h-4" />
            <span>
              {downloadingFormat === 'csv'
                ? 'Preparing CSV...'
                : `Download CSV — ${selectedLabel}`}
            </span>
          </button>
        </div>
      </div>

      {/* Filters & Top-N Controls */}
      <div className="bg-white p-5 rounded-2xl border border-slate-200 shadow-xs space-y-5">
        <div className="flex items-center justify-between flex-wrap gap-2">
          <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-slate-700">
            <SlidersHorizontal className="w-4 h-4 text-blue-600" />
            <span>Export Configuration</span>
          </div>

          {preview?.exam && (
            preview.exam.is_published ? (
              <span className="inline-flex items-center gap-1.5 px-3 py-1 bg-emerald-50 text-emerald-700 border border-emerald-200 rounded-full text-[11px] font-bold uppercase tracking-wider">
                <CheckCircle2 className="w-3.5 h-3.5" /> Official Published Snapshot
              </span>
            ) : (
              <span className="inline-flex items-center gap-1.5 px-3 py-1 bg-amber-50 text-amber-700 border border-amber-200 rounded-full text-[11px] font-bold uppercase tracking-wider">
                <Clock className="w-3.5 h-3.5" /> Live Evaluated Ranks (Pre-Publication)
              </span>
            )
          )}
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
          {/* Exam Selector */}
          <div>
            <label className="block text-[11px] font-bold text-slate-500 uppercase mb-1">
              Target Examination *
            </label>
            <select
              value={selectedExamId}
              onChange={(e) => setSelectedExamId(e.target.value)}
              className="w-full px-3 py-2 text-xs font-semibold border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-blue-600"
            >
              {exams.map((ex) => (
                <option key={ex.id} value={ex.id}>
                  {ex.code} - {ex.title}
                </option>
              ))}
            </select>
          </div>

          {/* Zone Filter */}
          <div>
            <label className="block text-[11px] font-bold text-slate-500 uppercase mb-1">
              Zone Filter (Optional)
            </label>
            <select
              value={selectedZoneId}
              onChange={(e) => {
                setSelectedZoneId(e.target.value);
                setSelectedCenterId('');
              }}
              className="w-full px-3 py-2 text-xs font-semibold border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-blue-600"
            >
              <option value="">All Zones</option>
              {zones.map((z) => (
                <option key={z.id} value={z.id}>
                  {z.name} ({z.code})
                </option>
              ))}
            </select>
          </div>

          {/* Center Filter */}
          <div>
            <label className="block text-[11px] font-bold text-slate-500 uppercase mb-1">
              Center Filter (Optional)
            </label>
            <select
              value={selectedCenterId}
              onChange={(e) => setSelectedCenterId(e.target.value)}
              className="w-full px-3 py-2 text-xs font-semibold border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-blue-600"
            >
              <option value="">All Centers</option>
              {filteredCenters.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name} ({c.code})
                </option>
              ))}
            </select>
          </div>

          {/* Status Filter */}
          <div>
            <label className="block text-[11px] font-bold text-slate-500 uppercase mb-1">
              Result Status
            </label>
            <select
              value={statusFilter}
              onChange={(e) => setStatusFilter(e.target.value)}
              className="w-full px-3 py-2 text-xs font-semibold border border-slate-200 rounded-xl bg-white focus:ring-2 focus:ring-blue-600"
            >
              <option value="all">All Evaluated Candidates</option>
              <option value="passed">Passed Only</option>
              <option value="failed">Failed Only</option>
            </select>
          </div>
        </div>

        {/* Top-N Selector */}
        <div className="pt-4 border-t border-slate-100 space-y-2.5">
          <div className="flex items-center gap-2 text-[11px] font-bold uppercase tracking-wider text-slate-600">
            <Trophy className="w-3.5 h-3.5 text-amber-500" />
            <span>Select Merit Range (Top N)</span>
          </div>

          <div className="flex flex-wrap items-center gap-2">
            {PRESET_LIMITS.map((preset) => {
              const active = limitMode === preset.value;
              return (
                <button
                  key={preset.label}
                  type="button"
                  onClick={() => setLimitMode(preset.value)}
                  className={`px-3.5 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer border ${
                    active
                      ? 'bg-blue-600 text-white border-blue-600 shadow-xs'
                      : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                  }`}
                >
                  {preset.label}
                </button>
              );
            })}

            <div className="flex items-center gap-1.5 ml-1">
              <button
                type="button"
                onClick={() => setLimitMode('custom')}
                className={`px-3 py-2 rounded-xl text-xs font-bold transition-all cursor-pointer border ${
                  limitMode === 'custom'
                    ? 'bg-blue-600 text-white border-blue-600 shadow-xs'
                    : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-slate-100'
                }`}
              >
                Custom Top
              </button>

              {limitMode === 'custom' && (
                <input
                  type="number"
                  min={1}
                  max={50000}
                  value={customLimit}
                  onChange={(e) => setCustomLimit(e.target.value)}
                  placeholder="e.g. 25, 75, 150"
                  autoFocus
                  className="w-36 px-3 py-2 text-xs font-bold border border-blue-400 rounded-xl bg-white focus:outline-hidden focus:ring-2 focus:ring-blue-600"
                />
              )}
            </div>
          </div>

          <p className="text-[11px] text-slate-500">
            Export includes all 23 candidate fields: Overall/Zone/Center Merit, Reg No., Name, Mobile, Email, College, HSC Batch, Gender, Guardian Phone, Address, Zone, Center, Room, Seat, Merit Score, Percentage, Status, and Correct/Incorrect/Unanswered counts.
          </p>
        </div>
      </div>

      {error && (
        <div className="p-3.5 bg-rose-50 border border-rose-200 rounded-xl text-xs font-semibold text-rose-700">
          {error}
        </div>
      )}

      {/* Summary Cards */}
      <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
        <div className="bg-white p-3.5 rounded-xl border border-slate-200">
          <span className="text-[10px] uppercase font-bold text-slate-400 block">Total Evaluated</span>
          <strong className="text-xl font-black text-slate-900">{summary.total_evaluated ?? 0}</strong>
        </div>

        <div className="bg-white p-3.5 rounded-xl border border-slate-200">
          <span className="text-[10px] uppercase font-bold text-slate-400 block">Matching Filters</span>
          <strong className="text-xl font-black text-slate-700">{summary.total_matching ?? 0}</strong>
        </div>

        <div className="bg-white p-3.5 rounded-xl border border-blue-200 bg-blue-50/30">
          <span className="text-[10px] uppercase font-bold text-blue-600 block">Ready to Export</span>
          <strong className="text-xl font-black text-blue-700">{summary.export_count ?? 0}</strong>
        </div>

        <div className="bg-white p-3.5 rounded-xl border border-slate-200">
          <span className="text-[10px] uppercase font-bold text-slate-400 block">Highest Score</span>
          <strong className="text-xl font-black text-emerald-600">{summary.highest_score ?? 0}</strong>
        </div>

        <div className="bg-white p-3.5 rounded-xl border border-slate-200">
          <span className="text-[10px] uppercase font-bold text-slate-400 block">Cutoff Score ({selectedLabel})</span>
          <strong className="text-xl font-black text-amber-600">{summary.cutoff_score ?? 0}</strong>
        </div>
      </div>

      {/* Live Preview Table */}
      <div className="bg-white rounded-2xl border border-slate-200 shadow-xs overflow-hidden">
        <div className="p-4 border-b border-slate-100 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
          <div className="flex items-center gap-2">
            <Award className="w-5 h-5 text-amber-500" />
            <h3 className="text-sm font-bold text-slate-900">
              Export Preview ({selectedLabel})
            </h3>
          </div>
          <span className="text-[11px] font-semibold text-slate-500">
            Showing {previewRows.length} of {summary.export_count ?? 0} candidates to be exported
          </span>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full text-left text-xs border-collapse">
            <thead>
              <tr className="bg-slate-50 border-b border-slate-200 text-slate-500 uppercase text-[10px] font-bold">
                <th className="py-3 px-3 text-center">Merit</th>
                <th className="py-3 px-4">Candidate &amp; Reg No.</th>
                <th className="py-3 px-4">Mobile &amp; Contact</th>
                <th className="py-3 px-4">Institution &amp; Batch</th>
                <th className="py-3 px-4">Zone &amp; Center</th>
                <th className="py-3 px-4 text-right">Merit Score</th>
                <th className="py-3 px-4 text-center">Status</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100 font-medium text-slate-700">
              {loading ? (
                <tr>
                  <td colSpan={7} className="py-10 text-center text-slate-400">
                    Loading merit export preview...
                  </td>
                </tr>
              ) : previewRows.length === 0 ? (
                <tr>
                  <td colSpan={7} className="py-10 text-center text-slate-400">
                    No evaluated results match the selected criteria.
                  </td>
                </tr>
              ) : (
                previewRows.map((item, idx) => (
                  <tr key={`${item.registration_number}-${idx}`} className="hover:bg-slate-50/70">
                    <td className="py-3 px-3 text-center">
                      <span
                        className={`inline-flex items-center justify-center min-w-7 h-7 px-1.5 rounded-full font-black text-xs ${
                          item.overall_merit === 1
                            ? 'bg-amber-100 text-amber-800 ring-2 ring-amber-300'
                            : item.overall_merit <= 10
                              ? 'bg-blue-100 text-blue-800'
                              : 'bg-slate-100 text-slate-700'
                        }`}
                      >
                        {item.overall_merit}
                      </span>
                    </td>
                    <td className="py-3 px-4">
                      <div className="font-bold text-slate-900">{item.student_name}</div>
                      <div className="text-[11px] font-mono font-bold text-blue-600">
                        Reg: {item.registration_number}
                      </div>
                    </td>
                    <td className="py-3 px-4">
                      <div className="font-mono text-slate-800 flex items-center gap-1">
                        <Phone className="w-3 h-3 text-slate-400" />
                        <span>{item.phone || 'N/A'}</span>
                      </div>
                      {item.email && (
                        <div className="text-[10px] text-slate-400 truncate max-w-[180px]">
                          {item.email}
                        </div>
                      )}
                    </td>
                    <td className="py-3 px-4">
                      <div className="text-slate-800 font-semibold max-w-[220px] truncate" title={item.institution || ''}>
                        {item.institution || '—'}
                      </div>
                      <div className="text-[10px] text-slate-400">
                        {item.hsc_batch || 'N/A'}
                      </div>
                    </td>
                    <td className="py-3 px-4">
                      <div className="text-slate-800 font-semibold flex items-center gap-1">
                        <MapPin className="w-3 h-3 text-slate-400 shrink-0" />
                        <span>{item.zone_name || 'N/A'}</span>
                      </div>
                      <div className="text-[10px] text-slate-400 truncate max-w-[180px]" title={item.center_name || ''}>
                        {item.center_name || 'N/A'}
                      </div>
                    </td>
                    <td className="py-3 px-4 text-right">
                      <div className="font-black text-sm text-slate-900">{item.obtained_marks}</div>
                      <div className="text-[10px] text-slate-400">{item.percentage}%</div>
                    </td>
                    <td className="py-3 px-4 text-center">
                      {item.is_passed ? (
                        <span className="inline-block px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-emerald-50 text-emerald-700 border border-emerald-200">
                          PASSED
                        </span>
                      ) : (
                        <span className="inline-block px-2 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider bg-rose-50 text-rose-700 border border-rose-200">
                          FAILED
                        </span>
                      )}
                    </td>
                  </tr>
                ))
              )}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
