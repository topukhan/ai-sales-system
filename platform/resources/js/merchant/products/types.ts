export type Availability = 'in_stock' | 'low_stock' | 'out_of_stock';

export const availabilityLabels: Record<Availability, string> = { in_stock: 'In stock', low_stock: 'Low stock', out_of_stock: 'Out of stock' };

export interface Product {
  id: number;
  sku: string | null;
  name: string;
  description: string | null;
  price: string;
  is_active: boolean;
  availability: Availability | null;
  editable: boolean;
}

export interface ProductPage { data: Product[]; meta: { total: number; page: number; last_page: number } }

export type Field = 'sku' | 'name' | 'price' | 'description' | 'availability' | 'is_active';

export const fieldLabels: Record<Field, string> = {
  sku: 'Code', name: 'Name', price: 'Price', description: 'Description', availability: 'Availability', is_active: 'Active',
};

export type Columns = Record<Field, number | null>;

export interface Upload { id: number; headers: string[]; columns: Columns; rows: number }

type Value = string | boolean | null;
export type Changes = Partial<Record<Field, { from: Value; to: Value }>>;

export interface ImportRow {
  line: number;
  sku: string | null;
  name: string | null;
  values?: Partial<Record<Field, Value>>;
  changes?: Changes;
  reason: string | null;
}

export interface Preview { revision: string; new: ImportRow[]; changed: ImportRow[]; unchanged: number; bad: ImportRow[] }

export interface Saved { created: number; updated: number; unchanged: number; conflicts: ImportRow[]; bad: ImportRow[] }

export function shown(field: string, value: Value | undefined): string {
  if (value === null || value === undefined || value === '') return 'nothing';
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  return field === 'availability' ? availabilityLabels[value as Availability] : value;
}
