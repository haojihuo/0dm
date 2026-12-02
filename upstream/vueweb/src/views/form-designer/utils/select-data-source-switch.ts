/** 切换选择数据的数据源时，清掉只对原来源有效的配置。 */
export function selectDataSettingsClearedOnSourceChange(): {
  processConfigured: false;
  selectedDisplayFields: string[];
  selectedDisplayFieldIds: string[];
  filters: unknown[];
  filterMatchMode: 'all';
  mappingRules: unknown[];
  formDisplayFields: string[];
  formDisplayFieldIds: string[];
  formDisplayConfigured: false;
  sortField: '';
  sortOrder: 'asc';
} {
  return {
    processConfigured: false,
    selectedDisplayFields: [],
    selectedDisplayFieldIds: [],
    filters: [],
    filterMatchMode: 'all',
    mappingRules: [],
    formDisplayFields: [],
    formDisplayFieldIds: [],
    formDisplayConfigured: false,
    sortField: '',
    sortOrder: 'asc',
  };
}
