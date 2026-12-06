import React, { useState, useEffect, useCallback } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import axios from 'axios';
import { Search, Printer, RotateCcw, AlertCircle, ArrowLeft } from 'lucide-react';

export default function ResultSearch() {
  const [searchParams, setSearchParams] = useSearchParams();
  const initialRegNo = searchParams.get('reg_no') || '';

  const [regNo, setRegNo] = useState(initialRegNo);
  const [result, setResult] = useState(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const fetchResult = useCallback(async (queryRegNo) => {
    const trimmed = queryRegNo.trim();
    if (!trimmed) {
      setError('Please enter your Registration Number.');
      return;
    }

    setLoading(true);
    setError('');

    try {
      const res = await axios.get('/api/public/results/search', {
        params: { reg_no: trimmed },
      });

      if (res.data?.success && res.data?.data) {
        setResult(res.data.data);
      } else {
        setResult(null);
        setError(res.data?.message || 'No result found for this Registration Number.');
      }
    } catch (err) {
      setResult(null);
      setError(
        err.response?.data?.message ||
          'No result found for this Registration Number. Please check and try again.'
      );
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (initialRegNo) {
      fetchResult(initialRegNo);
    }
  }, [initialRegNo, fetchResult]);

  const handleSubmit = (e) => {
    e.preventDefault();
    const trimmed = regNo.trim();
    if (!trimmed) {
      setError('Please enter your Registration Number.');
      return;
    }
    setSearchParams({ reg_no: trimmed });
    fetchResult(trimmed);
  };

  const handleReset = () => {
    setResult(null);
    setError('');
    setRegNo('');
    setSearchParams({});
  };

  const handlePrint = () => {
    window.print();
  };

  return (
    <div
      className="min-h-screen bg-white flex flex-col items-center py-6 sm:py-10 px-3 sm:px-4"
      style={{ fontFamily: 'Arial, Helvetica, sans-serif' }}
    >
      <div className="w-full max-w-[560px]">
        {/* Official Result Header Card (DGHS-style layout customized for NEXT MEDICALIAN / EdGenie) */}
        <div
          className="rounded-[6px] p-3 sm:p-4"
          style={{
            backgroundColor: '#d4f3d4',
            border: '1.5px solid #1f2937',
          }}
        >
          {/* White Inner Banner with Green Left Accent Bar */}
          <div
            className="bg-white flex items-center gap-3 sm:gap-4 px-3 py-2.5 sm:px-4 sm:py-3"
            style={{
              borderLeft: '11px solid #2e8b57',
            }}
          >
            <img
              src="/images/edgenie-logo.png"
              alt="EdGenie Logo"
              className="w-16 h-16 sm:w-[86px] sm:h-[86px] object-contain shrink-0"
            />

            <div className="flex-1 text-center min-w-0">
              <h1
                className="font-bold leading-tight tracking-tight text-[19px] sm:text-[24px]"
                style={{
                  color: '#2d8a4e',
                  fontFamily: 'Georgia, "Times New Roman", Times, serif',
                }}
              >
                NEXT MEDICALIAN Result 2026
              </h1>
              <div
                className="my-1.5 w-full"
                style={{ borderTop: '1px solid #2d8a4e' }}
              />
              <p className="text-[12px] sm:text-[14px] font-bold text-[#111111]">
                Organised by EdGenie
              </p>
            </div>
          </div>

          {/* Subtle Horizontal Divider */}
          <div
            className="my-3 w-full"
            style={{ borderTop: '1px solid #96b096' }}
          />

          {/* Golden-Yellow Title Strip */}
          <div
            className="w-full py-2 px-3 text-center font-bold text-[15px] sm:text-[18px] text-[#111111]"
            style={{ backgroundColor: '#ffc30b' }}
          >
            NEXT MEDICALIAN Result 2026
          </div>
        </div>

        {/* Search Form (shown prominently before a result is loaded) */}
        {!result && (
          <div
            className="mt-5 overflow-hidden print:hidden"
            style={{ border: '1.5px solid #333333' }}
          >
            <div
              className="py-2 px-3 text-center font-bold text-[14px] sm:text-[15px] text-[#111111]"
              style={{
                backgroundColor: '#ffc30b',
                borderBottom: '1px solid #333333',
              }}
            >
              Search Result by Registration Number
            </div>

            <form
              onSubmit={handleSubmit}
              className="p-4 sm:p-5 space-y-4"
              style={{ backgroundColor: '#f7faaa' }}
            >
              <div>
                <label
                  htmlFor="reg_no_input"
                  className="block text-[13px] sm:text-[14px] font-bold text-[#111111] mb-1.5"
                >
                  Reg No.
                </label>
                <div className="flex flex-col sm:flex-row gap-2.5">
                  <input
                    id="reg_no_input"
                    type="text"
                    value={regNo}
                    onChange={(e) => setRegNo(e.target.value)}
                    placeholder="Enter your Reg No. (e.g. 1876121187)"
                    autoFocus
                    className="flex-1 bg-white px-3 py-2 text-[14px] font-semibold text-[#111111] border border-[#333333] focus:outline-none focus:ring-2 focus:ring-[#2d8a4e]"
                  />
                  <button
                    type="submit"
                    disabled={loading}
                    className="inline-flex items-center justify-center gap-1.5 px-5 py-2 font-bold text-[14px] text-white transition-opacity cursor-pointer disabled:opacity-60"
                    style={{
                      backgroundColor: '#2d8a4e',
                      border: '1px solid #1f6338',
                    }}
                  >
                    <Search className="w-4 h-4" />
                    <span>{loading ? 'Searching...' : 'Result'}</span>
                  </button>
                </div>
              </div>

              {error && (
                <div className="flex items-start gap-2 p-2.5 bg-red-50 border border-red-400 text-red-800 text-[13px] font-semibold">
                  <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                  <span>{error}</span>
                </div>
              )}
            </form>
          </div>
        )}

        {/* Result Table (matches the reference picture layout directly beneath the header card) */}
        {result && (
          <>
            <div className="mt-5">
              <table
                className="w-full border-collapse"
                style={{ border: '1.5px solid #333333' }}
              >
                <thead>
                  <tr>
                    <th
                      colSpan={2}
                      className="py-2.5 px-3 text-center font-bold text-[14px] sm:text-[16px] text-[#111111]"
                      style={{
                        backgroundColor: '#ffc30b',
                        border: '1px solid #333333',
                      }}
                    >
                      Your result is below
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#111111] w-[36%] sm:w-[34%]"
                      style={{
                        backgroundColor: '#f0f48c',
                        border: '1px solid #333333',
                      }}
                    >
                      Reg No.
                    </td>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#222222]"
                      style={{
                        backgroundColor: '#f6f9a8',
                        border: '1px solid #333333',
                      }}
                    >
                      {result.reg_no}
                    </td>
                  </tr>
                  <tr>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#111111]"
                      style={{
                        backgroundColor: '#f0f48c',
                        border: '1px solid #333333',
                      }}
                    >
                      Student Name
                    </td>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#222222] uppercase"
                      style={{
                        backgroundColor: '#f6f9a8',
                        border: '1px solid #333333',
                      }}
                    >
                      {result.student_name}
                    </td>
                  </tr>
                  <tr>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#111111]"
                      style={{
                        backgroundColor: '#f0f48c',
                        border: '1px solid #333333',
                      }}
                    >
                      Merit Score
                    </td>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#222222]"
                      style={{
                        backgroundColor: '#f6f9a8',
                        border: '1px solid #333333',
                      }}
                    >
                      {result.merit_score}
                    </td>
                  </tr>
                  <tr>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#111111]"
                      style={{
                        backgroundColor: '#f0f48c',
                        border: '1px solid #333333',
                      }}
                    >
                      Merit Position
                    </td>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#222222]"
                      style={{
                        backgroundColor: '#f6f9a8',
                        border: '1px solid #333333',
                      }}
                    >
                      {result.merit_position}
                    </td>
                  </tr>
                  <tr>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px] text-[#111111]"
                      style={{
                        backgroundColor: '#f0f48c',
                        border: '1px solid #333333',
                      }}
                    >
                      Status
                    </td>
                    <td
                      className="py-2.5 px-3.5 font-bold text-[14px] sm:text-[15px]"
                      style={{
                        backgroundColor: '#f6f9a8',
                        border: '1px solid #333333',
                        color:
                          (result.status
                            ? result.status === 'Passed'
                            : Number(result.merit_score) >= 40)
                            ? '#15803d'
                            : '#b91c1c',
                      }}
                    >
                      {result.status || (Number(result.merit_score) >= 40 ? 'Passed' : 'Failed')}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>

            {/* Print & Search Another Actions (hidden when printing) */}
            <div className="mt-5 flex flex-wrap items-center justify-between gap-2.5 print:hidden">
              <button
                type="button"
                onClick={handleReset}
                className="inline-flex items-center gap-1.5 px-4 py-2 text-[13px] font-bold text-[#111111] bg-[#d4f3d4] hover:bg-[#c0ebc0] border border-[#2d8a4e] rounded cursor-pointer transition-colors"
              >
                <RotateCcw className="w-4 h-4" />
                <span>Search Another Reg No.</span>
              </button>

              <button
                type="button"
                onClick={handlePrint}
                className="inline-flex items-center gap-1.5 px-4 py-2 text-[13px] font-bold text-white bg-[#2d8a4e] hover:bg-[#236f3e] border border-[#1f6338] rounded cursor-pointer transition-colors"
              >
                <Printer className="w-4 h-4" />
                <span>Print Result</span>
              </button>
            </div>
          </>
        )}

        {/* Footer Back Link (hidden when printing) */}
        <div className="mt-6 text-center print:hidden">
          <Link
            to="/login"
            className="inline-flex items-center gap-1.5 text-xs font-bold text-[#2d8a4e] hover:underline"
          >
            <ArrowLeft className="w-3.5 h-3.5" />
            <span>Back to Portal Login</span>
          </Link>
        </div>
      </div>
    </div>
  );
}
