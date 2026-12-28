import { authStore } from '@/core/stores/auth.js';
import { API_BASE } from '@/core/config/api.js';

/**
 * Shared Coordinator dashboard figures from GET /api/coordinator/summary.
 *
 * The backend computes every value from the whole projects table (never from a
 * paginated or filtered list), so Coordinator Overview, Reports and the Projects
 * page all show the same totals. Resolves to null when the summary can't be
 * loaded, so callers can show a placeholder instead of a wrong number.
 *
 * Shape: { total_projects, in_progress, proposed, closed, urgent_open,
 *          students_assigned, average_progress, in_progress_without_tasks }
 */
export async function fetchCoordinatorSummary() {
  const token = authStore?.token || localStorage.getItem('token') || localStorage.getItem('access_token');
  if (!token) return null;

  try {
    const response = await fetch(`${API_BASE}/coordinator/summary`, {
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${token}`,
      },
    });
    if (!response.ok) return null;
    const body = await response.json().catch(() => ({}));
    return body?.data && typeof body.data === 'object' ? body.data : null;
  } catch (error) {
    return null;
  }
}

/** Display helper: the value, or an em dash when the summary is unavailable. */
export function summaryValue(summary, key, suffix = '') {
  if (!summary || summary[key] === undefined || summary[key] === null) return '—';
  return `${summary[key]}${suffix}`;
}

/** Short note for the Average Progress card, e.g. "Across 15 in-progress projects · 13 without tasks". */
export function averageProgressNote(summary) {
  if (!summary) return 'In-progress projects';
  const count = Number(summary.in_progress) || 0;
  const noTasks = Number(summary.in_progress_without_tasks) || 0;
  const base = `Across ${count} in-progress project${count === 1 ? '' : 's'}`;
  return noTasks > 0 ? `${base} · ${noTasks} without tasks` : base;
}
