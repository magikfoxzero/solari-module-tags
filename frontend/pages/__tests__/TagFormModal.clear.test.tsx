import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, fireEvent, waitFor } from '@/test/test-utils';
import { TagFormModal } from '../TagFormModal';
import type { Tag } from '@/types/models';

vi.mock('@/modules/tags/api', () => ({
  createTag: vi.fn(),
  updateTag: vi.fn(),
}));
vi.mock('@/modules/folders/api', () => ({ addItemToFolder: vi.fn() }));
vi.mock('@/store/toastStore', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() } }));

import * as tagsApi from '@/modules/tags/api';

const makeTag = (over: Partial<Tag> = {}): Tag => ({
  record_id: 'tag-1',
  partition_id: 'part-1',
  created_by: 'user-1',
  updated_by: null,
  created_at: '2026-11-01T09:00:00Z',
  updated_at: '2026-11-01T09:00:00Z',
  is_public: false,
  name: 'Urgent',
  description: 'Needs a reply today',
  color: '#ef4444',
  icon: 'flame',
  category: 'Priority',
  is_system: false,
  usage_count: 3,
  ...over,
});

describe('TagFormModal edit', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(tagsApi.updateTag).mockResolvedValue(makeTag({ description: null, icon: null }));
  });

  it('sends null for an emptied description and icon (undefined was dropped: the old values stayed)', async () => {
    const onSave = vi.fn(() => Promise.resolve());
    render(<TagFormModal tag={makeTag()} onClose={vi.fn()} onSave={onSave} />);

    fireEvent.change(screen.getByDisplayValue('Needs a reply today'), { target: { value: '' } });
    fireEvent.change(screen.getByDisplayValue('flame'), { target: { value: ' ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Update Tag' }));

    await waitFor(() =>
      expect(tagsApi.updateTag).toHaveBeenCalledWith(
        'tag-1',
        expect.objectContaining({ description: null, icon: null }),
      ),
    );
    expect(onSave).toHaveBeenCalled();
  });
});
