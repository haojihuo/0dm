import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import {
  type DefaultLinkageConfig,
  type DefaultLinkageSortOrder,
  LINKAGE_CREATED_AT_SORT,
} from './default-value-utils';
import {
  type SelectDataPickerTableGroup,
  type SelectDataServerQuery,
  buildSelectDataServerQuery,
} from './select-data-runtime-utils';

export type DefaultLinkageQueryPlan =
  | { kind: 'empty' }
  | { kind: 'query'; query: SelectDataServerQuery & { page: 1; per_page: 1 } };

function linkageResultGroups(item: FormDesignerDisplayFieldItem): SelectDataPickerTableGroup[] {
  const column = {
    key: item.display_path || item.field_id,
    label: item.label || item.display_path || item.field_id,
    fieldItem: item,
  };
  if (!item.subform_field_id) return [{ kind: 'root', column }];
  const containerLabel = String(item.display_path ?? '').split('.')[0] || '子表';
  return [
    {
      kind: 'subform',
      label: containerLabel,
      subformFieldId: item.subform_field_id,
      columns: [column],
    },
  ];
}

function linkageSortOrder(order: DefaultLinkageSortOrder | undefined): DefaultLinkageSortOrder {
  return order === 'asc' ? 'asc' : 'desc';
}

/**
 * 联动查询一次只取排序后的第一条。
 * 筛选和排序都交给服务端，因此条数上限不会换成另一条记录。
 * 未配置排序字段时按来源创建时间。
 */
export function buildDefaultLinkageQuery(input: {
  linkage: DefaultLinkageConfig;
  sourceItem: FormDesignerDisplayFieldItem;
  fieldById: Map<string, FormDesignerDisplayFieldItem>;
  fieldByPath: Map<string, FormDesignerDisplayFieldItem>;
  currentFormModel: Record<string, unknown>;
  dialogFieldBySchemaId: Map<string, Record<string, unknown>>;
}): DefaultLinkageQueryPlan {
  const usesCreatedTime =
    !input.linkage.sortField || input.linkage.sortField === LINKAGE_CREATED_AT_SORT;
  const plan = buildSelectDataServerQuery({
    groups: linkageResultGroups(input.sourceItem),
    filters: input.linkage.filters,
    filterMatchMode: input.linkage.filterMatchMode,
    sortField: usesCreatedTime ? '' : input.linkage.sortField,
    sortOrder: linkageSortOrder(input.linkage.sortOrder),
    fieldById: input.fieldById,
    fieldByPath: input.fieldByPath,
    currentFormModel: input.currentFormModel,
    dialogFieldBySchemaId: input.dialogFieldBySchemaId,
  });
  if (plan.kind === 'empty') return { kind: 'empty' };

  return {
    kind: 'query',
    query: {
      ...plan.query,
      sort_field: plan.query.sort_field || LINKAGE_CREATED_AT_SORT,
      sort_order: linkageSortOrder(input.linkage.sortOrder),
      page: 1,
      per_page: 1,
    },
  };
}
