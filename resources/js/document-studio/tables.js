export const studioTables = {
    soa_ledger: { keys: ['date', 'or_number', 'amount', 'balance'], head: ['Date Paid', 'OR / Invoice No.', 'Amount Paid (PHP)', 'Balance (PHP)'], widths: [17.4, 28.3, 27.2, 27.1] },
    tor_competencies: { keys: ['code', 'title', 'grade', 'status'], head: ['Course Code', 'Course Title', 'Final Grade', 'Remarks'], widths: [15.5, 49.3, 15.5, 19.7] },
    soa_assessments: { keys: ['item', 'amount'], head: ['Assessment', 'Amount'], widths: [70, 30] },
    soa_payments: { keys: ['date', 'particulars', 'or_number', 'amount', 'status'], head: ['Date', 'Particulars', 'Receipt', 'Amount', 'Status'], widths: [18, 28, 18, 18, 18] },
};

export function tableBinding(field) {
    return [field.binding, field.name, field.content].find(value => typeof value === 'string' && studioTables[value.replace(/[{}]/g, '').trim()])?.replace(/[{}]/g, '').trim();
}

export function tableColumnKeys(field) {
    const binding = tableBinding(field);
    if (binding === 'tor_competencies' && Array.isArray(field.head) && field.head.length === 5) {
        return ['code', 'title', 'hours', 'grade', 'status'];
    }
    return studioTables[binding]?.keys || null;
}

export function normalizeStudioSchema(field, plugins) {
    const defaults = plugins[field.type]?.propPanel?.defaultSchema || {};
    const schema = { ...structuredClone(defaults), ...field };
    // Laravel converts empty request strings to null; pdfme requires string content.
    schema.content = field.content ?? defaults.content ?? '';
    const binding = tableBinding(field);
    const definition = studioTables[binding];
    if (field.type === 'table' && definition) {
        const expectedLen = (binding === 'tor_competencies' && Array.isArray(field.head) && field.head.length === 5)
            ? 5
            : definition.keys.length;
        const fallbackWidths = expectedLen === 5 ? [16, 43, 10, 10, 21] : definition.widths;
        schema.head = field.head?.length === expectedLen ? field.head : definition.head;
        schema.headWidthPercentages = field.headWidthPercentages?.length === expectedLen ? field.headWidthPercentages : fallbackWidths;
        schema.content = /^\s*\[/.test(field.content || '') ? field.content : '[]';
        schema.tableStyles = { ...defaults.tableStyles, ...field.tableStyles };
        schema.columnStyles = { ...defaults.columnStyles, ...field.columnStyles };
        schema.bodyStyles = { ...defaults.bodyStyles, fontSize: 9, padding: { top: 2, bottom: 2, left: 2, right: 2 }, ...field.bodyStyles };
        schema.headStyles = { ...defaults.headStyles, fontSize: 9, padding: { top: 2, bottom: 2, left: 2, right: 2 }, ...field.headStyles };
    }
    return schema;
}
