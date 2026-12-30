/** Case and accents set aside, so "facturacion" finds "Facturación". */
export function folded(text: string): string {
  return text.normalize("NFD").replaceAll(/\p{M}/gu, "").toLowerCase();
}
