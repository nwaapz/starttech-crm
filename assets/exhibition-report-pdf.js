// PDF layout for /crm/exhibition-clients. The caller supplies the existing
// jsPDF, autoTable, and Persian font setup from the CRM bundle.
export async function saveExhibitionReport({ rows, filename, title, showEvent, jsPDF, autoTable, loadFont }) {
  const pdf = new jsPDF({ orientation: 'portrait' });
  const font = await loadFont(pdf);
  const pageWidth = pdf.internal.pageSize.getWidth();
  const margin = 14;
  const ink = [30, 45, 68];
  const blue = [18, 61, 120];
  const muted = [94, 108, 124];
  const green = [19, 125, 68];
  const red = [185, 48, 48];

  const clean = value => {
    const text = Array.isArray(value) ? value.join('، ') : String(value ?? '').trim();
    return text || '—';
  };
  const answerColor = (question, value) => {
    if (!/درخواست (خرید|نمایندگی)/.test(question)) return ink;
    const normalized = clean(value).trim();
    if (['دارم', 'بله', 'yes', 'Yes'].includes(normalized)) return green;
    if (['ندارم', 'خیر', 'no', 'No'].includes(normalized)) return red;
    return ink;
  };
  const drawPageHeader = () => {
    pdf.setFillColor(...blue);
    pdf.rect(0, 0, pageWidth, 25, 'F');
    pdf.setFont(font, 'normal');
    pdf.setFontSize(15);
    pdf.setTextColor(255, 255, 255);
    pdf.text(title, pageWidth - margin, 16, { align: 'right' });
    pdf.setTextColor(...ink);
  };

  drawPageHeader();
  let y = 33;
  for (const row of rows) {
    const answers = Object.entries(row.answers || {})
      .filter(([question]) => !['نام و نام خانوادگی', 'شماره تلفن'].includes(question))
      .map(([question, value]) => [question, clean(value)]);
    const clientTitle = `مشتری ${row.id}  |  ${clean(row.name)}  |  ${clean(row.phone)}`;
    const extra = [row.created_at ? `تاریخ ثبت: ${row.created_at}` : ''];
    if (showEvent) extra.push(`رویداد: ${clean(row.event_name)}`);
    const body = answers.length ? answers : [['پاسخ‌های فرم', '—']];

    autoTable(pdf, {
      startY: y,
      head: [[{ content: clientTitle, colSpan: 2, styles: { fillColor: blue, textColor: [255, 255, 255], fontSize: 11, cellPadding: 4 } }]],
      body: [
        [{ content: extra.filter(Boolean).join('     '), colSpan: 2, styles: { fillColor: [236, 242, 249], textColor: muted, fontSize: 9.5 } }],
        ...body,
      ],
      theme: 'grid',
      styles: { font, fontSize: 10.5, cellPadding: 3.2, halign: 'right', valign: 'middle', textColor: ink, lineColor: [220, 226, 234], lineWidth: 0.15, overflow: 'linebreak' },
      headStyles: { font, halign: 'right' },
      columnStyles: { 0: { cellWidth: 68 }, 1: { cellWidth: pageWidth - margin * 2 - 68 } },
      margin: { left: margin, right: margin, top: 31, bottom: 17 },
      showHead: 'everyPage',
      rowPageBreak: 'avoid',
      didParseCell(data) {
        if (data.section !== 'body' || data.row.index === 0) return;
        if (data.column.index === 0) data.cell.styles.textColor = blue;
        if (data.column.index === 1) data.cell.styles.textColor = answerColor(String(body[data.row.index - 1]?.[0] ?? ''), body[data.row.index - 1]?.[1]);
      },
      didDrawCell(data) {
        if (data.section !== 'body' || data.row.index === 0 || data.column.index !== 0) return;
        // The bundled Vazirmatn face has no bold variant. A fine stroke gives
        // question labels a bold appearance while retaining the same font.
        pdf.setFont(font, 'normal');
        pdf.setFontSize(10.5);
        pdf.setTextColor(...blue);
        pdf.setDrawColor(...blue);
        pdf.setLineWidth(0.13);
        const lines = data.cell.text;
        const lineHeight = 5.2;
        const x = data.cell.x + data.cell.width - 3.2;
        const firstY = data.cell.y + (data.cell.height - lines.length * lineHeight) / 2 + 3.8;
        lines.forEach((line, index) => pdf.text(line, x, firstY + index * lineHeight, { align: 'right', renderingMode: 'fillThenStroke' }));
        pdf.setTextColor(...ink);
      },
      didDrawPage() { drawPageHeader(); },
    });
    y = pdf.lastAutoTable.finalY + 7;
    if (y > pdf.internal.pageSize.getHeight() - 34) {
      pdf.addPage();
      drawPageHeader();
      y = 33;
    }
  }
  if (!rows.length) {
    pdf.setFontSize(11);
    pdf.text('موردی برای نمایش وجود ندارد.', pageWidth - margin, 37, { align: 'right' });
  }
  pdf.save(filename);
}
