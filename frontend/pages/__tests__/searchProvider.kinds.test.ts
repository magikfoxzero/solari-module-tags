import { describe, it, expect, vi } from 'vitest';
import tagsModule from '../../index';
import { getCapabilities } from '@/shared/capabilities';

vi.mock('@/modules/tags/api', () => ({
  searchTags: vi.fn(() => Promise.resolve({
    tags: [
      { record_id: 't1', name: 'Official', is_system: true, is_public: true, created_by: 'u-sys', partition_id: 'p1' },
      { record_id: 't2', name: 'Mine', is_system: false, is_public: false, created_by: 'u-me', partition_id: 'p1' },
    ],
    pagination: { total: 2, per_page: 20, current_page: 1, last_page: 1, from: 1, to: 2 },
  })),
}));

/**
 * The tags search provider (the relationship pickers' source) answers each tag with what its kind
 * is read from (TAGKIND-7, coverage/tags.md TAG-09): is_system, is_public, its creator and
 * partition - so a picker can group and mark it. It answered the id and name alone.
 */
describe('tags search provider', () => {
  it('answers each tag with its kind\'s fields', async () => {
    tagsModule.registerCapabilities?.();
    const provider = getCapabilities('search:provider').find(p => p.id === 'tags');
    expect(provider).toBeDefined();

    const results = await provider!.search('o', { perPage: 20 });

    expect(results).toEqual([
      { record_id: 't1', name: 'Official', is_system: true, is_public: true, created_by: 'u-sys', partition_id: 'p1' },
      { record_id: 't2', name: 'Mine', is_system: false, is_public: false, created_by: 'u-me', partition_id: 'p1' },
    ]);
  });
});
