import { authStore } from '@/core/stores/auth.js';
import { API_BASE } from '@/core/config/api.js';
import { fetchCoordinatorSummary, summaryValue, averageProgressNote } from '../services/coordinatorSummary.js';

function getAuthToken() {
  return authStore?.token || localStorage.getItem('token') || localStorage.getItem('access_token') || null;
}

function formatLabel(value, fallback = '—') {
  if (value === null || value === undefined || value === '') return fallback;
  return String(value)
    .replace(/[_-]+/g, ' ')
    .replace(/\s+/g, ' ')
    .replace(/\b\w/g, (char) => char.toUpperCase());
}

function getProjectProgress(project) {
  const modules = Array.isArray(project?.modules) ? project.modules : [];
  const tasks = modules.flatMap((module) => Array.isArray(module.tasks) ? module.tasks : []);
  const total = tasks.length;
  const completed = tasks.filter((task) => String(task.status || '').toLowerCase() === 'completed').length;
  const percent = total ? Math.round((completed / total) * 100) : 0;
  return { total, completed, percent };
}

async function fetchProjects() {
  const token = getAuthToken();
  if (!token) {
    throw new Error('Authentication required. Please log in again.');
  }

  const response = await fetch(`${API_BASE}/coordinator/projects`, {
    headers: {
      'Content-Type': 'application/json',
      'Accept': 'application/json',
      'Authorization': `Bearer ${token}`,
    },
  });

  if (!response.ok) {
    const errorData = await response.json().catch(() => ({}));
    throw new Error(errorData.error || errorData.message || errorData.status || 'Unable to load project data.');
  }

  const data = await response.json();
  if (Array.isArray(data)) {
    return data;
  }
  if (Array.isArray(data?.data)) {
    return data.data;
  }
  return [];
}

async function fetchFinanceSummary() {
  const token = getAuthToken();
  if (!token) {
    return null;
  }

  try {
    const response = await fetch(`${API_BASE}/finance/dashboard`, {
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${token}`,
      },
    });

    if (!response.ok) {
      return null;
    }

    return await response.json();
  } catch (error) {
    return null;
  }
}

function formatCurrency(value) {
  const amount = Number(value) || 0;
  return `₹${amount.toLocaleString('en-IN')}`;
}

export async function CoordinatorHome(route, router) {
  const container = document.createElement('div');
  container.className = 'coordinator-dashboard';

  try {
    const [projects, financeSummary, summary] = await Promise.all([
      fetchProjects(),
      fetchFinanceSummary(),
      fetchCoordinatorSummary(),
    ]);

    const totalProfit = financeSummary && financeSummary.totalProfit !== undefined
      ? financeSummary.totalProfit
      : null;

    // KPI cards come from GET /api/coordinator/summary (computed over all projects
    // on the backend), not from the paginated project list used for the table below.

    const rows = projects.slice(0, 4).map((project) => {
      const progress = getProjectProgress(project);
      return `
        <tr class="coordinator-row-clickable" data-project-id="${project.id}" tabindex="0">
          <td>
            <strong>${project.title || 'Untitled project'}</strong>
          </td>
          <td>${project.client_name || '—'}</td>
          <td>${Array.isArray(project.students) ? project.students.length : 0}</td>
          <td><span class="designation-badge ${String(project.priority || 'normal').toLowerCase()}">${formatLabel(project.priority || 'Normal')}</span></td>
          <td>
            <div class="progress-container">
              <div class="progress-bar">
                <div class="progress-fill" style="width: ${progress.percent}%"></div>
              </div>
              <span>${progress.percent}%</span>
            </div>
          </td>
          <td>
            <span class="priority-badge ${String(project.priority || 'normal').toLowerCase()}">${formatLabel(project.priority || 'Normal')}</span>
          </td>
          <td>
            <button class="coord-btn coord-btn-secondary" data-id="${project.id}">View details</button>
          </td>
        </tr>
      `;
    }).join('');

    container.innerHTML = `
      <div class="coordinator-header">
        <div>
          <h1>Coordinator Workspace</h1>
          <p>Overview of active project work, team allocation, and delivery progress.</p>
        </div>

        <span class="coordinator-role-badge">Co-ordinator</span>
      </div>

      <div class="coordinator-kpi-grid">
        <div class="coordinator-kpi-card kpi-primary" data-nav="/coordinator/projects" tabindex="0" role="button">
          <div class="coordinator-kpi-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
          </div>
          <span>In Progress Projects</span>
          <strong>${summaryValue(summary, 'in_progress')}</strong>
          <small>Out of ${summaryValue(summary, 'total_projects')} total projects</small>
        </div>

        <div class="coordinator-kpi-card kpi-teal" data-nav="/coordinator/students" tabindex="0" role="button">
          <div class="coordinator-kpi-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
          </div>
          <span>Students Assigned</span>
          <strong>${summaryValue(summary, 'students_assigned')}</strong>
          <small>Distinct students on in-progress projects</small>
        </div>

        <div class="coordinator-kpi-card kpi-indigo" data-nav="/coordinator/projects" tabindex="0" role="button">
          <div class="coordinator-kpi-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
          </div>
          <span>Average Progress</span>
          <strong>${summaryValue(summary, 'average_progress', '%')}</strong>
          <small>${averageProgressNote(summary)}</small>
        </div>

        <div class="coordinator-kpi-card kpi-amber" data-nav="/coordinator/projects" tabindex="0" role="button">
          <div class="coordinator-kpi-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
          </div>
          <span>Urgent Projects</span>
          <strong>${summaryValue(summary, 'urgent_open')}</strong>
          <small>Open (not closed) urgent projects</small>
        </div>

        <div class="coordinator-kpi-card kpi-crimson" data-nav="/coordinator/finance" tabindex="0" role="button">
          <div class="coordinator-kpi-icon">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><line x1="12" y1="1" x2="12" y2="23"></line><path d="M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6"></path></svg>
          </div>
          <span>Total Profit</span>
          <strong>${totalProfit !== null ? formatCurrency(totalProfit) : '—'}</strong>
          <small>Revenue minus costs</small>
        </div>
      </div>

      <div class="coordinator-panel">
        <div class="coordinator-panel-header">
          <div>
            <h2>Projects in progress</h2>
            <p>Recent record summary for the active coordinator workspace.</p>
          </div>

          <button class="coord-btn coord-btn-primary" data-action="view-all-projects">View all projects</button>
        </div>

        <div class="coordinator-table-wrapper">
          <table class="coordinator-table">
            <thead>
              <tr>
                <th>Project</th>
                <th>Client</th>
                <th>Students</th>
                <th>Priority</th>
                <th>Progress</th>
                <th>Type</th>
                <th>Action</th>
              </tr>
            </thead>
            <tbody>
              ${rows || '<tr><td colspan="7">No projects found.</td></tr>'}
            </tbody>
          </table>
        </div>
      </div>
    `;

    container.querySelector('[data-action="view-all-projects"]')?.addEventListener('click', () => {
      router.push('/coordinator/projects');
    });

    container.querySelectorAll('.coordinator-kpi-card[data-nav]').forEach((card) => {
      const navigate = () => router.push(card.dataset.nav);
      card.addEventListener('click', navigate);
      card.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          navigate();
        }
      });
    });

    container.querySelectorAll('tr[data-project-id]').forEach((row) => {
      const navigateToProject = (e) => {
        if (e.target.closest('a')) return;
        router.push(`/coordinator/projects/${row.dataset.projectId}`);
      };
      row.addEventListener('click', navigateToProject);
      row.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          navigateToProject(e);
        }
      });
    });

    return container;
  } catch (error) {
    container.innerHTML = `
      <div class="coordinator-panel coordinator-empty-state">
        <h2>Unable to load coordinator workspace</h2>
        <p>${error.message || 'Something went wrong while loading the project list.'}</p>
      </div>
    `;
    return container;
  }
}

export default CoordinatorHome;