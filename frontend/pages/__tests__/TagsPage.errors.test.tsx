import { describe, it, expect, vi } from 'vitest';
import { render, waitFor } from '@/test/test-utils';
import { TagsPage } from '../TagsPage';
import { toast } from '@/store/toastStore';

// A failed load only logged and showed the empty list, which read "no tags".

vi.mock('@/modules/tags/api', () => ({
  listTags: vi.fn(() => Promise.reject(new Error('The tags service is down'))),
  searchTags: vi.fn(),
  exportTags: vi.fn(),
}));
vi.mock('@/store/toastStore', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() } }));

describe('TagsPage load failure', () => {
  it('tells the user the tags could not be loaded', async () => {
    render(<TagsPage />);

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Error', 'The tags service is down'));
  });
});
