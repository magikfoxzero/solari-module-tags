import { describe, it, expect, vi, beforeEach } from 'vitest';
import { render, screen, waitFor, within } from '@/test/test-utils';
import { TagsPage } from '../TagsPage';
import { useAuthStore } from '@/store/authStore';
import type { User } from '@/types/api.types';
import type { Tag } from '@/types/models';

const tag = (record_id: string, name: string, is_public: boolean, is_system: boolean): Tag => ({
  record_id, name, is_public, is_system, partition_id: 'p1', created_by: 'u-me', updated_by: null,
  created_at: '2026-12-07T00:00:00Z', updated_at: '2026-12-07T00:00:00Z',
  description: null, color: null, icon: null, category: null, usage_count: 0,
} as Tag);

vi.mock('@/modules/tags/api', () => ({
  listTags: vi.fn(() => Promise.resolve({
    tags: [tag('t1', 'Official', true, true), tag('t2', 'Team', true, false), tag('t3', 'Divorce lawyer', false, false)],
    pagination: { total: 3, per_page: 20, current_page: 1, last_page: 1, from: 1, to: 3 },
  })),
  searchTags: vi.fn(),
  exportTags: vi.fn(),
}));

/**
 * The tags app shows each tag's kind (TAGKIND-7, coverage/tags.md TAG-09, TAG-10): a Kind column
 * (System / Partition / Personal) in place of Visibility's Public / Private, and on each chip an
 * icon whose tooltip names the kind ("System tag", "Shared in <partition>", "Personal").
 */
describe('TagsPage: kinds', () => {
  beforeEach(() => {
    useAuthStore.setState({
      user: { record_id: 'u-me', partition_id: 'p1' } as User,
      partitions: [{ id: 'p1', name: 'Kind Partition' }],
      selectedPartitionId: 'p1',
    });
  });

  it('shows each tag\'s kind in a Kind column and on its chip', async () => {
    render(<TagsPage />);
    await waitFor(() => expect(screen.getByText('Official')).toBeInTheDocument());

    expect(screen.getByRole('columnheader', { name: 'Kind' })).toBeInTheDocument();
    expect(screen.queryByRole('columnheader', { name: 'Visibility' })).toBeNull();
    for (const [name, kind, mark] of [
      ['Official', 'System', 'System tag'],
      ['Team', 'Partition', 'Shared in Kind Partition'],
      ['Divorce lawyer', 'Personal', 'Personal'],
    ] as const) {
      const row = screen.getByText(name).closest('tr');
      expect(row, name).not.toBeNull();
      expect(within(row as HTMLElement).getByText(kind)).toBeInTheDocument();
      expect(within(row as HTMLElement).getAllByRole('img', { name: mark }).length).toBeGreaterThan(0);
    }
    expect(screen.queryByText('Public')).toBeNull();
    expect(screen.queryByText('Private')).toBeNull();
  });
});
