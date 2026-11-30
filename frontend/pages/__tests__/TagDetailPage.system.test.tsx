/**
 * System tags (TagsPlugin::systemTagRefusal()): only a system user may edit or delete one. With
 * the real auth store: the page reads the current user from it.
 */
import { describe, it, expect, vi, beforeEach } from 'vitest';
import { AxiosError, AxiosHeaders, type AxiosResponse, type InternalAxiosRequestConfig } from 'axios';
import { Route, Routes } from 'react-router-dom';
import { render, screen, fireEvent, waitFor, within } from '@/test/test-utils';
import { defined } from '@/test/defined';
import { TagDetailPage } from '../TagDetailPage';
import { getTag, deleteTag } from '../../api';
import { toast } from '@/store/toastStore';
import { useAuthStore } from '@/store/authStore';
import type { User } from '@/types/api.types';
import type { Tag } from '@/types/models';

vi.mock('../../api', () => ({
  getTag: vi.fn(),
  deleteTag: vi.fn(),
  createTag: vi.fn(),
  updateTag: vi.fn(),
}));

vi.mock('@/store/toastStore', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn(), info: vi.fn() },
}));

// An error as the API client rejects it for an HTTP error response
const apiError = (status: number, data: unknown) => {
  const config: InternalAxiosRequestConfig = { headers: new AxiosHeaders() };
  const response: AxiosResponse = { status, statusText: '', headers: {}, config, data };
  return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, {}, response);
};

const makeUser = (over: Partial<User> = {}): User => ({
  record_id: 'user-1',
  partition_id: 'partition-1',
  username: 'tester',
  email: null,
  first_name: null,
  last_name: null,
  is_system_user: false,
  is_active: true,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
  ...over,
});

const makeTag = (over: Partial<Tag> = {}): Tag => ({
  record_id: 'tag-1',
  partition_id: 'partition-1',
  created_by: 'user-1',
  updated_by: null,
  created_at: '2026-01-01T00:00:00Z',
  updated_at: '2026-01-01T00:00:00Z',
  is_public: true,
  name: 'Urgent',
  description: null,
  color: '#9C27B0',
  icon: null,
  category: null,
  is_system: true,
  usage_count: 0,
  ...over,
});

const renderPage = () =>
  render(
    <Routes>
      <Route path="/apps/tags/:id" element={<TagDetailPage />} />
      <Route path="/apps/tags" element={<div>Tags list</div>} />
    </Routes>,
    { initialEntries: ['/apps/tags/tag-1'] },
  );

const confirmDelete = async () => {
  fireEvent.click(await screen.findByRole('button', { name: 'Delete' }));
  const dialog = within(defined(screen.getByRole('heading', { name: 'Confirm Deletion' }).parentElement, 'the confirm dialog'));
  fireEvent.click(dialog.getByRole('button', { name: 'Delete' }));
  return dialog;
};

describe('TagDetailPage: Edit and Delete on a system tag', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useAuthStore.setState({ user: makeUser() });
    vi.mocked(getTag).mockResolvedValue(makeTag());
  });

  // The page offered them to nobody, but the server lets a system user edit and delete one.
  it('shows them to a system user', async () => {
    useAuthStore.setState({ user: makeUser({ is_system_user: true }) });
    renderPage();

    expect(await screen.findByRole('button', { name: 'Edit' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Delete' })).toBeInTheDocument();
  });

  it('hides them from everyone else', async () => {
    renderPage();

    expect(await screen.findByText('Tag Information')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Edit' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Delete' })).not.toBeInTheDocument();
  });

  it('lets a system user delete it', async () => {
    useAuthStore.setState({ user: makeUser({ is_system_user: true }) });
    vi.mocked(deleteTag).mockResolvedValue(undefined);
    renderPage();

    await confirmDelete();

    expect(await screen.findByText('Tags list')).toBeInTheDocument();
    expect(deleteTag).toHaveBeenCalledWith('tag-1');
  });

  // The catch toasted a fixed "Failed to delete tag": the server's reason was lost.
  it("says why a delete was refused and stays on the tag", async () => {
    vi.mocked(getTag).mockResolvedValue(makeTag({ is_system: false }));
    vi.mocked(deleteTag).mockRejectedValue(apiError(403, { value: false, result: 'Permission denied' }));
    renderPage();

    const dialog = await confirmDelete();

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Error', 'Permission denied'));
    expect(screen.queryByText('Tags list')).not.toBeInTheDocument();
    expect(dialog.getByRole('button', { name: 'Delete' })).toBeEnabled();
  });
});
