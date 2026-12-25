"""Read-only conversion of the professional planning template. Requires openpyxl."""
import datetime as dt
import json
import sys
import openpyxl

book = openpyxl.load_workbook(sys.argv[1], data_only=True)
result = {}
for sheet in book:
    year = int(sheet.title.split()[-1])
    first = dt.date(year, 3 if year == 2025 else 1, 1)
    n = sheet.max_column - 7
    for offset, cell in enumerate(sheet[6 if year == 2025 else 10][7:]):
        date = first + dt.timedelta(days=offset)
        if cell.value != (date.day if year == 2025 else dt.datetime.combine(date, dt.time())):
            raise ValueError(cell.coordinate)
    def series(row):
        cells = sheet[row][7:]
        values = {i: c.value for i, c in enumerate(cells) if c.value is not None}
        notes = {i: c.comment.text for i, c in enumerate(cells) if c.comment}
        return [values, notes]
    totals = [series(i) for i in range(3, 5 if year == 2025 else 7)]
    jobs = []
    for i in range(7, sheet.max_row, 2):
        if i == 9 and year != 2025:
            continue
        if not sheet.cell(i, 1).value:
            if any(series(j)[0] for j in (i, i+1)):
                raise ValueError(i)
            continue
        rows = []
        for j in (i, i+1):
            start, status, duration, sold, progress = [c.value for c in sheet[j][2:7]]
            if isinstance(start, dt.datetime):
                start = start.strftime('%d/%m/%Y')
            rows.append([start, status, duration, sold, progress, *series(j)])
        note = sheet.cell(i, 1).comment
        jobs.append([i, sheet.cell(i, 1).value, rows, note.text if note else None])
    result[year] = [first.isoformat(), n, totals, jobs]
    print(year, n, len(jobs), sum(len(r[5]) for job in jobs for r in job[2]))
with open(sys.argv[2], 'x', encoding='utf8') as f:
    json.dump(result, f, ensure_ascii=False, allow_nan=False, separators=(',', ':'))
