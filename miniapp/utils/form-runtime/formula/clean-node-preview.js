/**
 * defaultFormulaText 求值引擎（PC cleanNodePreview.ts L284–L1674，esbuild TS→JS）
 */
import { parseNumericish } from "./formula-numeric-parse.js";
import { pinyinHeadCharLite } from "./pinyin-initial-lite.js";
function rowGet(row, field) {
  const f = field.trim();
  if (f === "") return null;
  if (Object.hasOwn(row, f)) return row[f];
  for (const k of Object.keys(row)) {
    if (String(k) === f) return row[k];
  }
  return null;
}
function isPlainTextLiteral(expr) {
  const t = expr.trim();
  if (t === "") return false;
  if (t[0] === "'" || t[0] === '"') return true;
  if (/\[[^\]]+\]/.test(t)) return false;
  if (/[A-Za-z_\u4E00-\u9FFF][\w\u4E00-\u9FFF]*\s*\(/u.test(t)) return false;
  if (/^[\d.+\-*\/()\s]+$/.test(t)) return false;
  return true;
}
function numberToken(f) {
  if (!Number.isFinite(f)) return "0";
  const s = f.toFixed(12).replace(/\.?0+$/, "");
  return s === "" || s === "-" ? "0" : s;
}
function parseAddSub(s, i) {
  let v = parseMulDiv(s, i);
  while (i.pos < s.length) {
    const op = s[i.pos];
    if (op !== "+" && op !== "-") break;
    i.pos++;
    const r = parseMulDiv(s, i);
    v = op === "+" ? v + r : v - r;
  }
  return v;
}
function parseMulDiv(s, i) {
  let v = parseUnary(s, i);
  while (i.pos < s.length) {
    const op = s[i.pos];
    if (op !== "*" && op !== "/") break;
    i.pos++;
    const r = parseUnary(s, i);
    v = op === "*" ? v * r : r !== 0 ? v / r : 0;
  }
  return v;
}
function parseUnary(s, i) {
  if (i.pos < s.length && s[i.pos] === "-") {
    i.pos++;
    return -parseUnary(s, i);
  }
  if (i.pos < s.length && s[i.pos] === "+") {
    i.pos++;
    return parseUnary(s, i);
  }
  return parsePrimary(s, i);
}
function parsePrimary(s, i) {
  if (i.pos >= s.length) return 0;
  if (s[i.pos] === "(") {
    i.pos++;
    const v = parseAddSub(s, i);
    if (i.pos < s.length && s[i.pos] === ")") i.pos++;
    return v;
  }
  const start = i.pos;
  while (i.pos < s.length && /[0-9.]/.test(s[i.pos])) i.pos++;
  if (start === i.pos) return 0;
  return Number(s.slice(start, i.pos)) || 0;
}
function evalNumeric(expr, row) {
  let e = expr.trim().replace(
    /\[\s*([^\]]+?)\s*\]/g,
    (_, name) => numberToken(toNumberish(rowGet(row, name.trim())))
  );
  e = e.replace(/\s+/g, "");
  if (e === "" || !/^[0-9+\-*\/().]+$/.test(e)) return 0;
  const i = { pos: 0 };
  const v = parseAddSub(e, i);
  return i.pos < e.length ? 0 : v;
}
function balancedInner(expr, funcName) {
  const start = expr.toUpperCase().indexOf(funcName.toUpperCase());
  if (start < 0) return "";
  const open = start + funcName.length;
  if (open >= expr.length || expr[open] !== "(") return "";
  let depth = 0;
  for (let i = open; i < expr.length; i++) {
    const c = expr[i];
    if (c === "(") depth++;
    else if (c === ")") {
      depth--;
      if (depth === 0) return expr.slice(open + 1, i);
    }
  }
  return "";
}
function splitTopLevelComma(inner) {
  const parts = [];
  let buf = "";
  let depth = 0;
  let inQuote = null;
  for (let i = 0; i < inner.length; i++) {
    const ch = inner[i];
    if (inQuote) {
      buf += ch;
      if (ch === inQuote && (i === 0 || inner[i - 1] !== "\\")) inQuote = null;
      continue;
    }
    if ((ch === "'" || ch === '"') && (i === 0 || inner[i - 1] !== "\\")) {
      inQuote = ch;
      buf += ch;
      continue;
    }
    if (ch === "(") {
      depth++;
      buf += ch;
      continue;
    }
    if (ch === ")") {
      depth = Math.max(0, depth - 1);
      buf += ch;
      continue;
    }
    if (ch === "," && depth === 0) {
      parts.push(buf);
      buf = "";
      continue;
    }
    buf += ch;
  }
  if (buf !== "") parts.push(buf);
  return parts;
}
function stripQuotes(t) {
  const q = t[0];
  if ((q === "'" || q === '"') && t.length >= 2 && t.endsWith(q)) return t.slice(1, -1);
  return t;
}
function findTopLevelOp(s, op) {
  let depth = 0;
  let inQuote = null;
  for (let i = 0; i <= s.length - op.length; i++) {
    const ch = s[i];
    if (inQuote) {
      if (ch === inQuote && (i === 0 || s[i - 1] !== "\\")) inQuote = null;
      continue;
    }
    if (ch === "'" || ch === '"') {
      inQuote = ch;
      continue;
    }
    if (ch === "(") {
      depth++;
      continue;
    }
    if (ch === ")") {
      depth = Math.max(0, depth - 1);
      continue;
    }
    if (depth === 0 && s.slice(i, i + op.length) === op) return i;
  }
  return null;
}
function looseEq(a, b) {
  if (a == null && b == null) return true;
  if (a == null || b == null) return false;
  if (typeof a === "number" && typeof b === "number") return Math.abs(a - b) < 1e-9;
  if (typeof a === "number" && !Number.isNaN(Number(b))) return Math.abs(a - Number(b)) < 1e-9;
  return String(a).trim() === String(b).trim();
}
function cmpNumPair(a, b) {
  const fa = typeof a === "number" ? a : Number(String(a).trim());
  const fb = typeof b === "number" ? b : Number(String(b).trim());
  if (Number.isFinite(fa) && Number.isFinite(fb)) {
    if (fa < fb) return -1;
    if (fa > fb) return 1;
    return 0;
  }
  return String(a).localeCompare(String(b));
}
function operandValue(expr, row) {
  const e = expr.trim();
  if (e === "") return null;
  if (/^\[[^\]]+\]$/.test(e)) return rowGet(row, e.slice(1, -1).trim());
  if (isFinite(Number(e)) && e !== "") return Number(e);
  if (e[0] === "'" || e[0] === '"') return stripQuotes(e);
  return evaluateWithArithmetic(e, row);
}
function isTruthy(v) {
  if (v == null) return false;
  if (typeof v === "boolean") return v;
  if (typeof v === "number") return Math.abs(v) > 1e-12;
  if (typeof v === "string") {
    const s = v.trim();
    return s !== "" && s.toLowerCase() !== "false" && s !== "0";
  }
  return true;
}
function evalConditionOrNumeric(cond, row) {
  const c = cond.trim();
  for (const op of [">=", "<=", "!=", "<>", "=", ">", "<"]) {
    const pos = findTopLevelOp(c, op);
    if (pos != null) {
      const l = c.slice(0, pos).trim();
      const r = c.slice(pos + op.length).trim();
      const lv = operandValue(l, row);
      const rv = operandValue(r, row);
      const o = op === "<>" ? "!=" : op;
      switch (o) {
        case "=":
          return looseEq(lv, rv);
        case "!=":
          return !looseEq(lv, rv);
        case ">":
          return cmpNumPair(lv, rv) > 0;
        case ">=":
          return cmpNumPair(lv, rv) >= 0;
        case "<":
          return cmpNumPair(lv, rv) < 0;
        case "<=":
          return cmpNumPair(lv, rv) <= 0;
        default:
          return false;
      }
    }
  }
  return isTruthy(evaluateWithArithmetic(c, row));
}
function evalIfs(expr, row) {
  const inner = balancedInner(expr, "IFS");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2 || parts.length % 2 !== 0) return null;
  for (let i = 0; i + 1 < parts.length; i += 2) {
    if (evalConditionOrNumeric(parts[i].trim(), row)) return evalGeneric(parts[i + 1].trim(), row);
  }
  return null;
}
function evalAnd(expr, row) {
  const inner = balancedInner(expr, "AND");
  const parts = splitTopLevelComma(inner);
  if (parts.length === 0) return false;
  for (const p of parts) {
    if (!evalConditionOrNumeric(p.trim(), row)) return false;
  }
  return true;
}
function evalOr(expr, row) {
  const inner = balancedInner(expr, "OR");
  const parts = splitTopLevelComma(inner);
  for (const p of parts) {
    if (evalConditionOrNumeric(p.trim(), row)) return true;
  }
  return false;
}
function evalXor(expr, row) {
  const inner = balancedInner(expr, "XOR");
  const parts = splitTopLevelComma(inner);
  let n = 0;
  for (const p of parts) {
    if (evalConditionOrNumeric(p.trim(), row)) n++;
  }
  return n % 2 === 1;
}
function evalNot(expr, row) {
  const inner = balancedInner(expr, "NOT");
  return !evalConditionOrNumeric(inner.trim(), row);
}
function isLogicEmptyValue(v) {
  if (v === null || v === void 0) return true;
  if (Array.isArray(v)) return v.length === 0;
  if (typeof v === "number") return Number.isNaN(v);
  if (typeof v === "string") return v.trim() === "";
  return false;
}
function evalHasEmptyText(expr, row) {
  const inner = balancedInner(expr, "HASEMPTYTEXT").trim();
  if (!inner) return false;
  const v = evalGeneric(inner, row);
  let arr = null;
  if (Array.isArray(v)) arr = v;
  else if (typeof v === "string") {
    try {
      const j = JSON.parse(v);
      if (Array.isArray(j)) arr = j;
    } catch {
      return false;
    }
  }
  if (!arr) return false;
  return arr.some((x) => String(x ?? "").trim() === "");
}
function evalTimeCompare(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "TIMECOMPARE"));
  const a = parseToDate(evalStringy((parts[0] ?? "").trim(), row));
  const b = parseToDate(evalStringy((parts[1] ?? "").trim(), row));
  if (!a || !b) return false;
  return a.getTime() > b.getTime();
}
function evalNumberCompare(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "NUMBERCOMPARE"));
  const a = evalNumeric((parts[0] ?? "0").trim(), row);
  const b = evalNumeric((parts[1] ?? "0").trim(), row);
  return a > b;
}
function evalBinaryLogicCompare(expr, row, fn, op) {
  const parts = splitTopLevelComma(balancedInner(expr, fn));
  if (parts.length < 2) return false;
  const l = evalGeneric(parts[0].trim(), row);
  const r = evalGeneric(parts[1].trim(), row);
  const c = cmpNumPair(l, r);
  switch (op) {
    case "eq":
      return looseEq(l, r);
    case "ne":
      return !looseEq(l, r);
    case "gt":
      return c > 0;
    case "ge":
      return c >= 0;
    case "lt":
      return c < 0;
    default:
      return false;
  }
}
function evalLogicLeading(expr, row) {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("IFS(")) return evalIfs(t, row);
  if (up.startsWith("IF(")) return evalIf(t, row);
  if (up.startsWith("HASEMPTYTEXT(")) return evalHasEmptyText(t, row);
  if (up.startsWith("NUMBERCOMPARE(")) return evalNumberCompare(t, row);
  if (up.startsWith("TIMECOMPARE(")) return evalTimeCompare(t, row);
  if (up.startsWith("ISEMPTY(")) {
    const inner = balancedInner(t, "ISEMPTY").trim();
    return isLogicEmptyValue(evalGeneric(inner, row));
  }
  if (up.startsWith("ISNULL(")) {
    const inner = balancedInner(t, "ISNULL").trim();
    const v = evalGeneric(inner, row);
    return v === null || v === void 0;
  }
  if (up.startsWith("GE(")) return evalBinaryLogicCompare(t, row, "GE", "ge");
  if (up.startsWith("GT(")) return evalBinaryLogicCompare(t, row, "GT", "gt");
  if (up.startsWith("LT(")) return evalBinaryLogicCompare(t, row, "LT", "lt");
  if (up.startsWith("NE(")) return evalBinaryLogicCompare(t, row, "NE", "ne");
  if (up.startsWith("EQ(")) return evalBinaryLogicCompare(t, row, "EQ", "eq");
  if (up.startsWith("AND(")) return evalAnd(t, row);
  if (up.startsWith("OR(")) return evalOr(t, row);
  if (up.startsWith("XOR(")) return evalXor(t, row);
  if (up.startsWith("NOT(")) return evalNot(t, row);
  if (up.startsWith("TRUE(")) return true;
  if (up.startsWith("FALSE(")) return false;
  return null;
}
function evalSplitJson(expr, row) {
  const inner = balancedInner(expr, "SPLIT");
  const parts = splitTopLevelComma(inner);
  const text = evalStringy((parts[0] ?? "").trim(), row);
  const delim = evalStringy((parts[1] ?? ",").trim(), row);
  const arr = delim === "" ? [text] : text.split(delim);
  return JSON.stringify(arr);
}
function evalArrayGetCell(expr, row) {
  const inner = balancedInner(expr, "ARRAYGET");
  const parts = splitTopLevelComma(inner);
  const raw = evalStringy((parts[0] ?? "").trim(), row);
  const idx = Math.max(1, Math.round(evalNumeric((parts[1] ?? "1").trim(), row)));
  try {
    const j = JSON.parse(raw);
    if (Array.isArray(j)) {
      const i = idx - 1;
      return j[i] == null ? "" : String(j[i]);
    }
  } catch {
  }
  const arr = raw.split(",");
  return (arr[idx - 1] ?? "").trim();
}
function evalMidExpr(expr, row) {
  const inner = balancedInner(expr, "MID");
  const parts = splitTopLevelComma(inner);
  const s = evalStringy((parts[0] ?? "").trim(), row);
  let start = Math.round(evalNumeric((parts[1] ?? "1").trim(), row));
  const lenPart = parts[2];
  if (start > 0) start -= 1;
  if (start < 0) start = 0;
  if (lenPart === void 0) return s.slice(start);
  const len = Math.max(0, Math.round(evalNumeric(lenPart.trim(), row)));
  return s.slice(start, start + len);
}
function evalLeftExpr(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "LEFT"));
  const s = evalStringy((parts[0] ?? "").trim(), row);
  const n = Math.max(0, Math.round(evalNumeric((parts[1] ?? "0").trim(), row)));
  const seg = Array.from(s);
  return seg.slice(0, n).join("");
}
function evalRightExpr(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "RIGHT"));
  const s = evalStringy((parts[0] ?? "").trim(), row);
  const n = Math.max(0, Math.round(evalNumeric((parts[1] ?? "0").trim(), row)));
  const seg = Array.from(s);
  return seg.slice(Math.max(0, seg.length - n)).join("");
}
function evalReplaceExpr(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "REPLACE"));
  const s = evalStringy((parts[0] ?? "").trim(), row);
  const start1 = Math.max(1, Math.round(evalNumeric((parts[1] ?? "1").trim(), row)));
  const n = Math.max(0, Math.round(evalNumeric((parts[2] ?? "0").trim(), row)));
  const newText = evalStringy((parts[3] ?? "").trim(), row);
  const seg = Array.from(s);
  const i0 = start1 - 1;
  return [...seg.slice(0, i0), ...Array.from(newText), ...seg.slice(i0 + n)].join("");
}
function evalReptExpr(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "REPT"));
  const s = evalStringy((parts[0] ?? "").trim(), row);
  let n = Math.floor(evalNumeric((parts[1] ?? "0").trim(), row));
  n = Math.max(0, Math.min(2e3, n));
  return s.repeat(n);
}
function evalRmbFormatExpr(expr, row) {
  const n = evalNumeric(balancedInner(expr, "RMBFORMAT"), row);
  try {
    return new Intl.NumberFormat("zh-CN", {
      style: "currency",
      currency: "CNY",
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    }).format(n);
  } catch {
    return `\xA5${Number.isFinite(n) ? n.toFixed(2) : "0.00"}`;
  }
}
function evalSearchExpr(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "SEARCH"));
  const find = evalStringy((parts[0] ?? "").trim(), row);
  const within = evalStringy((parts[1] ?? "").trim(), row);
  const start1 = parts[2] !== void 0 ? Math.max(1, Math.round(evalNumeric(parts[2].trim(), row))) : 1;
  const start0 = start1 - 1;
  const idx = within.toLowerCase().indexOf(find.toLowerCase(), start0);
  return idx < 0 ? 0 : idx + 1;
}
function evalTextFormat(expr, row) {
  const inner = balancedInner(expr, "TEXT");
  const parts = splitTopLevelComma(inner);
  const raw = evalStringy((parts[0] ?? "").trim(), row);
  if (parts.length < 2) return raw;
  const fmt = stripQuotes((parts[1] ?? "").trim());
  const n = Number(String(raw).replace(/,/g, "").trim());
  if (fmt === "0" || fmt === "0.") return Number.isFinite(n) ? String(Math.round(n)) : raw;
  if (fmt === "0.00" || fmt === "0.0") return Number.isFinite(n) ? n.toFixed(2) : raw;
  if (fmt.includes("%")) return Number.isFinite(n) ? `${(n * 100).toFixed(0)}%` : raw;
  return raw;
}
function evalTrimExpr(expr, row) {
  return evalStringy(balancedInner(expr, "TRIM").trim(), row).replace(/^\s+|\s+$/g, "");
}
function evalUuidExpr() {
  if (typeof crypto !== "undefined" && typeof crypto.randomUUID === "function") {
    return crypto.randomUUID();
  }
  return "xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx".replace(/[xy]/g, (c) => {
    const r = Math.random() * 16 | 0;
    const v = c === "x" ? r : r & 3 | 8;
    return v.toString(16);
  });
}
function evalValueExpr(expr, row) {
  const inner = balancedInner(expr, "VALUE");
  const s = evalStringy(inner.trim(), row).replace(/,/g, "").trim();
  const n = Number(s);
  return Number.isFinite(n) ? n : 0;
}
function pad2(n) {
  return String(n).padStart(2, "0");
}
function formatYmd(d) {
  return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
}
function formatYmdHms(d) {
  return `${formatYmd(d)} ${pad2(d.getHours())}:${pad2(d.getMinutes())}:${pad2(d.getSeconds())}`;
}
function parseToDate(raw) {
  const s = String(raw ?? "").trim();
  if (!s) return null;
  if (/^\d{4}\/\d{1,2}\/\d{1,2}/.test(s)) {
    const ts2 = Date.parse(s.replace(/\//g, "-"));
    if (!Number.isNaN(ts2)) return new Date(ts2);
  }
  if (/^-?\d+(\.\d+)?$/.test(s)) {
    const n = Number(s);
    if (!Number.isFinite(n)) return null;
    const a = Math.abs(n);
    if (a >= 1e12) return new Date(Math.round(n));
    if (a >= 1e9 && a < 1e12) return new Date(Math.round(n * 1e3));
    return null;
  }
  const normalized = s.includes("T") ? s : s.replace(/^(\d{4}-\d{2}-\d{2})\s+/, "$1T");
  const ts = Date.parse(normalized);
  if (Number.isNaN(ts)) return null;
  return new Date(ts);
}
function calendarDiffDays(a, b) {
  const ua = Date.UTC(a.getFullYear(), a.getMonth(), a.getDate());
  const ub = Date.UTC(b.getFullYear(), b.getMonth(), b.getDate());
  return Math.round((ua - ub) / 864e5);
}
function capDay360(d) {
  return d === 31 ? 30 : d;
}
function excelDays360US(d1, d2) {
  const y1 = d1.getFullYear();
  const m1 = d1.getMonth() + 1;
  let day1 = d1.getDate();
  const y2 = d2.getFullYear();
  const m2 = d2.getMonth() + 1;
  let day2 = d2.getDate();
  day1 = capDay360(day1);
  if (day2 === 31) {
    if (day1 === 30 || day1 === 31) day2 = 30;
  } else {
    day2 = capDay360(day2);
  }
  return (y2 - y1) * 360 + (m2 - m1) * 30 + (day2 - day1);
}
function isoWeekNumber(d) {
  const t = new Date(d.getFullYear(), d.getMonth(), d.getDate());
  const dayNr = (t.getDay() + 6) % 7;
  t.setDate(t.getDate() - dayNr + 3);
  const firstThursday = t.getTime();
  t.setMonth(0, 1);
  if (t.getDay() !== 4) {
    t.setMonth(0, 1 + (4 - t.getDay() + 7) % 7);
  }
  return 1 + Math.ceil((firstThursday - t.getTime()) / 6048e5);
}
function simpleWeekNumber(d) {
  const jan1 = new Date(d.getFullYear(), 0, 1);
  const diff = calendarDiffDays(d, jan1);
  const janDow = jan1.getDay();
  return Math.floor((diff + janDow) / 7) + 1;
}
function dateKeyLocal(d) {
  return d.getFullYear() * 1e4 + (d.getMonth() + 1) * 100 + d.getDate();
}
function parseHolidaySet(third, row) {
  const s = evalStringy(third.trim(), row).trim();
  const set = /* @__PURE__ */ new Set();
  if (!s) return set;
  try {
    const j = JSON.parse(s);
    if (Array.isArray(j)) {
      for (const x of j) {
        const dd = parseToDate(String(x ?? ""));
        if (dd) set.add(dateKeyLocal(dd));
      }
      return set;
    }
  } catch {
  }
  for (const part of s.split(/[,;|]/)) {
    const dd = parseToDate(part.trim());
    if (dd) set.add(dateKeyLocal(dd));
  }
  return set;
}
function isWeekend(d) {
  const w = d.getDay();
  return w === 0 || w === 6;
}
function isWorkdayDate(d, holidays) {
  return !isWeekend(d) && !holidays.has(dateKeyLocal(d));
}
function addCalendarDays(d, delta) {
  const x = new Date(
    d.getFullYear(),
    d.getMonth(),
    d.getDate() + delta,
    d.getHours(),
    d.getMinutes(),
    d.getSeconds(),
    d.getMilliseconds()
  );
  return x;
}
function evalNetworkDaysExpr(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "NETWORKDAYS"));
  const d1 = parseToDate(evalStringy((parts[0] ?? "").trim(), row));
  const d2 = parseToDate(evalStringy((parts[1] ?? "").trim(), row));
  if (!d1 || !d2) return 0;
  const holidays = parts[2] !== void 0 ? parseHolidaySet(parts[2], row) : /* @__PURE__ */ new Set();
  const loD = new Date(d1.getFullYear(), d1.getMonth(), d1.getDate());
  const hiD = new Date(d2.getFullYear(), d2.getMonth(), d2.getDate());
  const [lo, hi] = loD <= hiD ? [loD, hiD] : [hiD, loD];
  let n = 0;
  for (let cur = new Date(lo); cur <= hi; cur = addCalendarDays(cur, 1)) {
    if (isWorkdayDate(cur, holidays)) n++;
  }
  return n;
}
function evalWorkdayExpr(expr, row) {
  const parts = splitTopLevelComma(balancedInner(expr, "WORKDAY"));
  const start = parseToDate(evalStringy((parts[0] ?? "").trim(), row));
  const num = Math.round(evalNumeric((parts[1] ?? "0").trim(), row));
  if (!start) return "";
  const holidays = parts[2] !== void 0 ? parseHolidaySet(parts[2], row) : /* @__PURE__ */ new Set();
  let cur = new Date(
    start.getFullYear(),
    start.getMonth(),
    start.getDate(),
    start.getHours(),
    start.getMinutes(),
    start.getSeconds()
  );
  let remain = Math.abs(num);
  const step = num >= 0 ? 1 : -1;
  if (remain === 0) return formatYmdHms(cur);
  while (remain > 0) {
    cur = addCalendarDays(cur, step);
    if (isWorkdayDate(new Date(cur.getFullYear(), cur.getMonth(), cur.getDate()), holidays))
      remain--;
  }
  return formatYmdHms(cur);
}
function cascadeIntervalDays(expr, row, fn) {
  const inner = balancedInner(expr, fn);
  const parts = splitTopLevelComma(inner);
  let d1 = null;
  let d2 = null;
  if (parts.length >= 2) {
    d1 = parseToDate(evalStringy(parts[0].trim(), row));
    d2 = parseToDate(evalStringy(parts[1].trim(), row));
  } else if (parts.length === 1) {
    const raw = evalStringy(parts[0].trim(), row).trim();
    try {
      const o = JSON.parse(raw);
      const s0 = o.start ?? o.startDate ?? o.begin ?? o.Start;
      const e0 = o.end ?? o.endDate ?? o.finish ?? o.End;
      d1 = parseToDate(String(s0 ?? ""));
      d2 = parseToDate(String(e0 ?? ""));
    } catch {
    }
  }
  if (!d1 || !d2) return 0;
  return Math.abs(calendarDiffDays(d1, d2));
}
function evalTimeDiffUnit(expr, row, fn, unitMs) {
  const inner = balancedInner(expr, fn).trim();
  const idx = findLastTopLevelBinaryChar(inner, "-");
  if (idx != null) {
    const d1 = parseToDate(evalStringy(inner.slice(0, idx).trim(), row));
    const d2 = parseToDate(evalStringy(inner.slice(idx + 1).trim(), row));
    if (d1 && d2) return Math.floor((d1.getTime() - d2.getTime()) / unitMs);
  }
  const n = evalNumeric(inner, row);
  return Number.isFinite(n) ? Math.floor(n) : 0;
}
function tryEvalDate(expr, row) {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("CASCADEDATEINTERVALV2("))
    return cascadeIntervalDays(t, row, "CASCADEDATEINTERVALV2");
  if (up.startsWith("CASCADEDATEINTERVAL("))
    return cascadeIntervalDays(t, row, "CASCADEDATEINTERVAL");
  if (up.startsWith("DATE_FORMAT(")) {
    const inner = balancedInner(t, "DATE_FORMAT");
    const parts = splitTopLevelComma(inner);
    const raw = evalStringy((parts[0] ?? "").trim(), row);
    const fmt = stripQuotes((parts[1] ?? "").trim());
    const d = parseToDate(raw);
    if (!d) return "";
    const map = {
      "%Y": "Y",
      "%m": "m",
      "%d": "d",
      "%H": "H",
      "%i": "M",
      "%s": "S"
    };
    let phpFmt = fmt;
    for (const [k, v] of Object.entries(map)) phpFmt = phpFmt.split(k).join(v);
    return phpFmt.replace(/Y/g, () => String(d.getFullYear())).replace(/m/g, () => pad2(d.getMonth() + 1)).replace(/d/g, () => pad2(d.getDate())).replace(/H/g, () => pad2(d.getHours())).replace(/M/g, () => pad2(d.getMinutes())).replace(/S/g, () => pad2(d.getSeconds()));
  }
  if (up.startsWith("DATEDELTA(")) {
    const parts = splitTopLevelComma(balancedInner(t, "DATEDELTA"));
    const d = parseToDate(evalStringy((parts[0] ?? "").trim(), row));
    if (!d) return "";
    const delta = Math.round(evalNumeric((parts[1] ?? "0").trim(), row));
    const nd = new Date(d.getTime() + delta * 864e5);
    return formatYmdHms(nd);
  }
  if (up.startsWith("DAYBEGIN(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "DAYBEGIN").trim(), row));
    if (!d) return 0;
    const z = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 0, 0, 0, 0);
    return Math.floor(z.getTime() / 1e3);
  }
  if (up.startsWith("DAYEND(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "DAYEND").trim(), row));
    if (!d) return 0;
    const z = new Date(d.getFullYear(), d.getMonth(), d.getDate(), 23, 59, 59, 0);
    return Math.floor(z.getTime() / 1e3);
  }
  if (up.startsWith("DAYS360(")) {
    const parts = splitTopLevelComma(balancedInner(t, "DAYS360"));
    const a = parseToDate(evalStringy((parts[0] ?? "").trim(), row));
    const b = parseToDate(evalStringy((parts[1] ?? "").trim(), row));
    if (!a || !b) return 0;
    return excelDays360US(a, b);
  }
  if (up.startsWith("NETWORKDAYS(")) return evalNetworkDaysExpr(t, row);
  if (up.startsWith("ISOWEEKNUM(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "ISOWEEKNUM").trim(), row));
    return d ? isoWeekNumber(d) : 0;
  }
  if (up.startsWith("YEARBEGIN(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "YEARBEGIN").trim(), row));
    return d ? `${d.getFullYear()}-01-01` : "";
  }
  if (up.startsWith("YEAREND(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "YEAREND").trim(), row));
    return d ? `${d.getFullYear()}-12-31` : "";
  }
  if (up.startsWith("TIMESTAMP(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "TIMESTAMP").trim(), row));
    if (!d) return 0;
    return Math.floor(d.getTime() / 1e3);
  }
  if (up.startsWith("TIMED(")) return evalTimeDiffUnit(t, row, "TIMED", 864e5);
  if (up.startsWith("TIMEH(")) return evalTimeDiffUnit(t, row, "TIMEH", 36e5);
  if (up.startsWith("TIMEM(")) return evalTimeDiffUnit(t, row, "TIMEM", 6e4);
  if (up.startsWith("TIMES(")) return evalTimeDiffUnit(t, row, "TIMES", 1e3);
  if (up.startsWith("SYSTIME(") || up.startsWith("NOW(") || up.startsWith("TODAY(")) {
    const fn = up.startsWith("SYSTIME(") ? "SYSTIME" : up.startsWith("TODAY(") ? "TODAY" : "NOW";
    balancedInner(t, fn);
    return formatYmdHms(/* @__PURE__ */ new Date());
  }
  if (up.startsWith("WORKDAY(")) return evalWorkdayExpr(t, row);
  if (up.startsWith("WEEKNUM(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "WEEKNUM").trim(), row));
    return d ? simpleWeekNumber(d) : 0;
  }
  if (up.startsWith("MINUTE(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "MINUTE").trim(), row));
    return d ? d.getMinutes() : 0;
  }
  if (up.startsWith("SECOND(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "SECOND").trim(), row));
    return d ? d.getSeconds() : 0;
  }
  if (up.startsWith("DATE(")) {
    const inner = balancedInner(t, "DATE").trim();
    const d = parseToDate(evalStringy(inner, row));
    return d ? formatYmd(d) : "";
  }
  if (up.startsWith("DAYS(")) {
    const parts = splitTopLevelComma(balancedInner(t, "DAYS"));
    const a = parseToDate(evalStringy((parts[0] ?? "").trim(), row));
    const b = parseToDate(evalStringy((parts[1] ?? "").trim(), row));
    if (!a || !b) return 0;
    return calendarDiffDays(a, b);
  }
  if (up.startsWith("TIME(")) {
    const parts = splitTopLevelComma(balancedInner(t, "TIME"));
    const h = Math.floor(evalNumeric((parts[0] ?? "0").trim(), row));
    const m = Math.floor(evalNumeric((parts[1] ?? "0").trim(), row));
    const s = Math.floor(evalNumeric((parts[2] ?? "0").trim(), row));
    const sec = h * 3600 + m * 60 + s;
    return sec / 86400;
  }
  if (up.startsWith("HOUR(")) {
    const d = parseToDate(evalStringy(balancedInner(t, "HOUR").trim(), row));
    return d ? d.getHours() : 0;
  }
  if (up.startsWith("MONTH(")) return extractDatePart(balancedInner(t, "MONTH"), row, "Month");
  if (up.startsWith("YEAR(")) return extractDatePart(balancedInner(t, "YEAR"), row, "FullYear");
  if (up.startsWith("DAY(")) return extractDatePart(balancedInner(t, "DAY"), row, "Date");
  return null;
}
function tryEvalText(expr, row) {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("CONCATENATE(")) {
    const inner = balancedInner(t, "CONCATENATE");
    return splitTopLevelComma(inner).map((p) => evalStringy(p.trim(), row)).join("");
  }
  if (up.startsWith("ARRAYGET(")) return evalArrayGetCell(t, row);
  if (up.startsWith("PINYINHEADCHAR("))
    return pinyinHeadCharLite(evalStringy(balancedInner(t, "PINYINHEADCHAR").trim(), row));
  if (up.startsWith("REPLACE(")) return evalReplaceExpr(t, row);
  if (up.startsWith("REPT(")) return evalReptExpr(t, row);
  if (up.startsWith("RMBFORMAT(")) return evalRmbFormatExpr(t, row);
  if (up.startsWith("SEARCH(")) return evalSearchExpr(t, row);
  if (up.startsWith("SPLIT(")) return evalSplitJson(t, row);
  if (up.startsWith("MID(")) return evalMidExpr(t, row);
  if (up.startsWith("LEFT(")) return evalLeftExpr(t, row);
  if (up.startsWith("RIGHT(")) return evalRightExpr(t, row);
  if (up.startsWith("TEXT(")) return evalTextFormat(t, row);
  if (up.startsWith("TRIM(")) return evalTrimExpr(t, row);
  if (up.startsWith("UUID(")) return evalUuidExpr();
  if (up.startsWith("UPPER("))
    return evalStringy(balancedInner(t, "UPPER").trim(), row).toUpperCase();
  if (up.startsWith("LOWER("))
    return evalStringy(balancedInner(t, "LOWER").trim(), row).toLowerCase();
  if (up.startsWith("LENGTH(") || up.startsWith("LEN(")) {
    const fn = up.startsWith("LENGTH(") ? "LENGTH" : "LEN";
    const s = evalStringy(balancedInner(t, fn).trim(), row);
    return Array.from(s).length;
  }
  if (up.startsWith("VALUE(")) return evalValueExpr(t, row);
  return null;
}
function evalStringy(expr, row) {
  const t = expr.trim();
  if (!t) return "";
  const up = t.toUpperCase();
  if (up.startsWith("CONCAT(")) {
    const inner = balancedInner(t, "CONCAT");
    return splitTopLevelComma(inner).map((p) => evalStringy(p.trim(), row)).join("");
  }
  {
    const lg = evalLogicLeading(t, row);
    if (lg !== null) {
      if (typeof lg === "boolean") return lg ? "true" : "false";
      return String(lg);
    }
  }
  {
    const tx = tryEvalText(t, row);
    if (tx !== null) {
      if (typeof tx === "boolean") return tx ? "true" : "false";
      return String(tx);
    }
  }
  {
    const dt = tryEvalDate(t, row);
    if (dt !== null) {
      if (typeof dt === "boolean") return dt ? "true" : "false";
      return String(dt);
    }
  }
  {
    const mv = evalMathVariadicCall(t, row);
    if (mv !== null) return String(mv);
  }
  if (t[0] === "'" || t[0] === '"') return stripQuotes(t);
  if (up.startsWith("SUBSTRING(")) {
    return evalSubstringExpr(t, row);
  }
  if (/^\[[^\]]+\]$/.test(t)) {
    const v = rowGet(row, t.slice(1, -1).trim());
    return v == null ? "" : String(v);
  }
  if (isFinite(Number(t)) && t.trim() !== "") return String(t);
  return String(evaluateWithArithmetic(t, row));
}
function evalRound(expr, row) {
  const inner = balancedInner(expr, "ROUND");
  const parts = splitTopLevelComma(inner);
  const x = evaluateNumericExpr((parts[0] ?? "0").trim(), row);
  const n = parts[1] !== void 0 ? Math.max(0, Math.min(20, Math.round(evaluateNumericExpr(parts[1].trim(), row)))) : 0;
  const p = 10 ** n;
  return Math.round(x * p) / p;
}
function excelMod(n, d) {
  if (!Number.isFinite(n) || !Number.isFinite(d) || d === 0) return 0;
  return n - d * Math.floor(n / d);
}
function evalNumericVarargs(inner, row) {
  if (!inner.trim()) return [];
  return splitTopLevelComma(inner).map((p) => evaluateNumericExpr(p.trim(), row));
}
function isCountableForCount(v) {
  if (typeof v === "number") return Number.isFinite(v);
  const s = String(v ?? "").trim();
  if (s === "") return false;
  return Number.isFinite(Number(s));
}
function criteriaMatch(cell, criteriaDisplay, row) {
  const c = criteriaDisplay.trim();
  if (c === "") return false;
  const ops = [">=", "<=", "<>", "!=", "=", ">", "<"];
  for (const op of ops) {
    if (c.startsWith(op)) {
      const rhsRaw = c.slice(op.length).trim();
      const rv = operandValue(rhsRaw, row);
      const o = op === "<>" ? "!=" : op;
      switch (o) {
        case "=":
          return looseEq(cell, rv);
        case "!=":
          return !looseEq(cell, rv);
        case ">":
          return cmpNumPair(cell, rv) > 0;
        case ">=":
          return cmpNumPair(cell, rv) >= 0;
        case "<":
          return cmpNumPair(cell, rv) < 0;
        case "<=":
          return cmpNumPair(cell, rv) <= 0;
        default:
          return false;
      }
    }
  }
  return looseEq(cell, operandValue(c, row));
}
function evalSum(inner, row) {
  return evalNumericVarargs(inner, row).reduce((a, b) => a + b, 0);
}
function evalAverage(inner, row) {
  const xs = evalNumericVarargs(inner, row);
  if (xs.length === 0) return 0;
  return xs.reduce((a, b) => a + b, 0) / xs.length;
}
function evalProduct(inner, row) {
  const xs = evalNumericVarargs(inner, row);
  if (xs.length === 0) return 0;
  return xs.reduce((a, b) => a * b, 1);
}
function evalMaxMin(inner, row, pickMax) {
  const xs = evalNumericVarargs(inner, row).filter((x) => Number.isFinite(x));
  if (xs.length === 0) return 0;
  return pickMax ? Math.max(...xs) : Math.min(...xs);
}
function evalCount(inner, row) {
  let n = 0;
  for (const p of splitTopLevelComma(inner)) {
    if (isCountableForCount(operandValue(p.trim(), row))) n++;
  }
  return n;
}
function evalCountIf(expr, row) {
  const inner = balancedInner(expr, "COUNTIF");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2) return 0;
  const cell = operandValue((parts[0] ?? "").trim(), row);
  const crit = evalStringy((parts[1] ?? "").trim(), row);
  return criteriaMatch(cell, crit, row) ? 1 : 0;
}
function evalSumIf(expr, row) {
  const inner = balancedInner(expr, "SUMIF");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 3) return 0;
  const testVal = operandValue((parts[0] ?? "").trim(), row);
  const crit = evalStringy((parts[1] ?? "").trim(), row);
  if (!criteriaMatch(testVal, crit, row)) return 0;
  return evaluateNumericExpr((parts[2] ?? "0").trim(), row);
}
function evalLargeSmall(inner, row, largest) {
  const parts = splitTopLevelComma(inner);
  if (parts.length < 2) return 0;
  const k = Math.max(1, Math.round(evaluateNumericExpr(parts[parts.length - 1].trim(), row)));
  const vals = parts.slice(0, -1).map((p) => evaluateNumericExpr(p.trim(), row)).filter((x) => Number.isFinite(x));
  if (k < 1 || k > vals.length) return 0;
  const sorted = [...vals].sort((a, b) => largest ? b - a : a - b);
  return sorted[k - 1] ?? 0;
}
function evalCeiling(expr, row) {
  const inner = balancedInner(expr, "CEILING");
  const parts = splitTopLevelComma(inner);
  const x = evalNumeric((parts[0] ?? "0").trim(), row);
  if (parts.length < 2) return Math.ceil(x);
  const sig = evalNumeric((parts[1] ?? "1").trim(), row);
  if (!Number.isFinite(sig) || sig === 0) return Math.ceil(x);
  const m = Math.abs(sig);
  const ax = Math.abs(x);
  const rounded = Math.ceil(ax / m) * m;
  return x < 0 ? -rounded : rounded;
}
function evalFixed(expr, row) {
  const inner = balancedInner(expr, "FIXED");
  const parts = splitTopLevelComma(inner);
  const x = evalNumeric((parts[0] ?? "0").trim(), row);
  const dec = Math.max(0, Math.min(20, Math.round(evalNumeric((parts[1] ?? "2").trim(), row))));
  if (!Number.isFinite(x)) return Number(0).toFixed(dec);
  return x.toFixed(dec);
}
function evalLog(expr, row) {
  const inner = balancedInner(expr, "LOG");
  const parts = splitTopLevelComma(inner);
  const x = evalNumeric((parts[0] ?? "0").trim(), row);
  if (x <= 0 || !Number.isFinite(x)) return 0;
  if (parts.length < 2) return Math.log10(x);
  const base = evalNumeric((parts[1] ?? "10").trim(), row);
  if (base <= 0 || base === 1 || !Number.isFinite(base)) return 0;
  return Math.log(x) / Math.log(base);
}
function evalMathVariadicCall(expr, row) {
  const t = expr.trim();
  const up = t.toUpperCase();
  if (up.startsWith("SUMIF(")) return evalSumIf(t, row);
  if (up.startsWith("COUNTIF(")) return evalCountIf(t, row);
  if (up.startsWith("SUM(")) return evalSum(balancedInner(t, "SUM"), row);
  if (up.startsWith("AVERAGE(")) return evalAverage(balancedInner(t, "AVERAGE"), row);
  if (up.startsWith("PRODUCT(")) return evalProduct(balancedInner(t, "PRODUCT"), row);
  if (up.startsWith("MAX(")) return evalMaxMin(balancedInner(t, "MAX"), row, true);
  if (up.startsWith("MIN(") && !up.startsWith("MINUTE("))
    return evalMaxMin(balancedInner(t, "MIN"), row, false);
  if (up.startsWith("COUNT(")) return evalCount(balancedInner(t, "COUNT"), row);
  if (up.startsWith("MOD(")) {
    const parts = splitTopLevelComma(balancedInner(t, "MOD"));
    return excelMod(
      evalNumeric((parts[0] ?? "0").trim(), row),
      evalNumeric((parts[1] ?? "1").trim(), row)
    );
  }
  if (up.startsWith("POWER(")) {
    const parts = splitTopLevelComma(balancedInner(t, "POWER"));
    return evalNumeric((parts[0] ?? "0").trim(), row) ** evalNumeric((parts[1] ?? "1").trim(), row);
  }
  if (up.startsWith("SQRT(")) {
    const x = evalNumeric(balancedInner(t, "SQRT"), row);
    return x < 0 || !Number.isFinite(x) ? 0 : Math.sqrt(x);
  }
  if (up.startsWith("LOG(")) return evalLog(t, row);
  if (up.startsWith("INT(")) return Math.floor(evalNumeric(balancedInner(t, "INT"), row));
  if (up.startsWith("CEILING(")) return evalCeiling(t, row);
  if (up.startsWith("LARGE(")) return evalLargeSmall(balancedInner(t, "LARGE"), row, true);
  if (up.startsWith("SMALL(")) return evalLargeSmall(balancedInner(t, "SMALL"), row, false);
  if (up.startsWith("RAND(")) return Math.random();
  if (up.startsWith("RADIANS("))
    return evalNumeric(balancedInner(t, "RADIANS"), row) * Math.PI / 180;
  if (up.startsWith("COS(")) return Math.cos(evalNumeric(balancedInner(t, "COS"), row));
  if (up.startsWith("SIN(")) return Math.sin(evalNumeric(balancedInner(t, "SIN"), row));
  if (up.startsWith("COT(")) {
    const x = evalNumeric(balancedInner(t, "COT"), row);
    const tan = Math.tan(x);
    return !Number.isFinite(tan) || tan === 0 ? 0 : 1 / tan;
  }
  if (up.startsWith("FIXED(")) return evalFixed(t, row);
  return null;
}
function evalGeneric(expr, row) {
  const t = expr.trim();
  if (!t) return null;
  const up = t.toUpperCase();
  if (up.startsWith("CONCAT(")) return evalStringy(t, row);
  if (up.startsWith("ROUND(")) return evalRound(t, row);
  {
    const lg = evalLogicLeading(t, row);
    if (lg !== null) return lg;
  }
  {
    const tx = tryEvalText(t, row);
    if (tx !== null) return tx;
  }
  {
    const dt = tryEvalDate(t, row);
    if (dt !== null) return dt;
  }
  const mv = evalMathVariadicCall(t, row);
  if (mv !== null) return mv;
  if (t[0] === "'" || t[0] === '"') return stripQuotes(t);
  if (/^\[[^\]]+\]$/.test(t)) return rowGet(row, t.slice(1, -1).trim());
  if (/\[[^\]]+\]/.test(t) || /^[\d.+\-*\/()\s]+$/.test(t)) return evaluateWithArithmetic(t, row);
  return evalStringy(t, row);
}
function evalIf(expr, row) {
  const inner = balancedInner(expr, "IF");
  const parts = splitTopLevelComma(inner);
  if (parts.length < 3) return null;
  const ok = evalConditionOrNumeric(parts[0].trim(), row);
  return ok ? evalGeneric(parts[1].trim(), row) : evalGeneric(parts[2].trim(), row);
}
function extractDatePart(inner, row, part) {
  const raw = evalStringy(inner.trim(), row);
  const d = parseToDate(raw);
  if (!d) return 0;
  if (part === "FullYear") return d.getFullYear();
  if (part === "Month") return d.getMonth() + 1;
  return d.getDate();
}
function stripOuterParentheses(s) {
  let t = s.trim();
  while (t.length > 0 && t[0] === "(" && isWholeStringBalancedParens(t)) {
    t = t.slice(1, -1).trim();
  }
  return t;
}
function isWholeStringBalancedParens(s) {
  if (!s.startsWith("(")) return false;
  let depth = 0;
  for (let i = 0; i < s.length; i++) {
    const c = s[i];
    if (c === "(") depth++;
    else if (c === ")") {
      depth--;
      if (depth === 0) return i === s.length - 1;
    }
  }
  return false;
}
function isBinaryMinusAt(s, i) {
  if (s[i] !== "-") return false;
  let j = i - 1;
  while (j >= 0 && /\s/.test(s[j])) j--;
  if (j < 0) return false;
  const prev = s[j];
  return !"(,+-*/".includes(prev);
}
function isBinaryPlusAt(s, i) {
  if (s[i] !== "+") return false;
  let j = i - 1;
  while (j >= 0 && /\s/.test(s[j])) j--;
  if (j < 0) return false;
  const prev = s[j];
  return !"(,+-*/".includes(prev);
}
function findLastTopLevelBinaryChar(s, ops) {
  let depth = 0;
  let inQuote = null;
  for (let i = s.length - 1; i >= 0; i--) {
    const ch = s[i];
    if (inQuote !== null) {
      if (ch === inQuote && (i === 0 || s[i - 1] !== "\\")) inQuote = null;
      continue;
    }
    if (ch === "'" || ch === '"') {
      inQuote = ch;
      continue;
    }
    if (ch === ")") depth++;
    else if (ch === "(") depth = Math.max(0, depth - 1);
    else if (depth === 0 && ops.includes(ch)) {
      if (ch === "-" && !isBinaryMinusAt(s, i)) continue;
      if (ch === "+" && !isBinaryPlusAt(s, i)) continue;
      return i;
    }
  }
  return null;
}
function toNumberish(v) {
  return parseNumericish(v);
}
function evaluateWithArithmetic(expr, row) {
  expr = stripOuterParentheses(expr.trim());
  if (!expr) return null;
  const t = expr.trim();
  if (t.startsWith("-") && t.length > 1 && findLastTopLevelBinaryChar(t, "+-") === null) {
    return -toNumberish(evaluateWithArithmetic(t.slice(1).trim(), row));
  }
  if (t.startsWith("+") && findLastTopLevelBinaryChar(t, "+-") === null) {
    return evaluateWithArithmetic(t.slice(1).trim(), row);
  }
  let idx = findLastTopLevelBinaryChar(expr, "+-");
  if (idx != null) {
    const lhs = expr.slice(0, idx).trim();
    const rhs = expr.slice(idx + 1).trim();
    const op = expr[idx];
    if (lhs && rhs) {
      const lv = evaluateWithArithmetic(lhs, row);
      const rv = evaluateWithArithmetic(rhs, row);
      return op === "+" ? toNumberish(lv) + toNumberish(rv) : toNumberish(lv) - toNumberish(rv);
    }
  }
  idx = findLastTopLevelBinaryChar(expr, "*/");
  if (idx != null) {
    const lhs = expr.slice(0, idx).trim();
    const rhs = expr.slice(idx + 1).trim();
    const op = expr[idx];
    if (lhs && rhs) {
      const lv = toNumberish(evaluateWithArithmetic(lhs, row));
      const rv = toNumberish(evaluateWithArithmetic(rhs, row));
      return op === "*" ? lv * rv : rv === 0 ? 0 : lv / rv;
    }
  }
  return evaluateFormulaAtomic(expr, row);
}
function evaluateNumericExpr(e, row) {
  return toNumberish(evaluateWithArithmetic(e.trim(), row));
}
function evaluateFormulaAtomic(expr, row) {
  const up = expr.toUpperCase();
  if (up.startsWith("CONCAT(")) return evalStringy(expr, row);
  {
    const lg = evalLogicLeading(expr, row);
    if (lg !== null) return lg;
  }
  if (up.startsWith("ROUND(")) return evalRound(expr, row);
  {
    const tx = tryEvalText(expr, row);
    if (tx !== null) return tx;
  }
  {
    const dt = tryEvalDate(expr, row);
    if (dt !== null) return dt;
  }
  {
    const mv = evalMathVariadicCall(expr, row);
    if (mv !== null) return mv;
  }
  if (up.startsWith("ABS(")) return Math.abs(evaluateNumericExpr(balancedInner(expr, "ABS"), row));
  if (up.startsWith("CEIL("))
    return Math.ceil(evaluateNumericExpr(balancedInner(expr, "CEIL"), row));
  if (up.startsWith("FLOOR("))
    return Math.floor(evaluateNumericExpr(balancedInner(expr, "FLOOR"), row));
  if (up.startsWith("SUBSTRING(")) return evalSubstringExpr(expr, row);
  return evalNumeric(expr, row);
}
function evaluateFormula(expression, row, opts) {
  const expr = expression.trim();
  if (!expr) return null;
  const rt = (opts?.resultType ?? "").toLowerCase();
  if ((rt === "string" || rt === "text") && isPlainTextLiteral(expr)) {
    if (expr[0] === "'" || expr[0] === '"') return stripQuotes(expr);
    return expr;
  }
  return evaluateWithArithmetic(expr, row);
}
function evalSubstringExpr(expr, row) {
  const inner = balancedInner(expr, "SUBSTRING");
  const parts = splitTopLevelComma(inner);
  const s = evalStringy((parts[0] ?? "").trim(), row);
  let start = Math.round(evaluateNumericExpr((parts[1] ?? "1").trim(), row));
  const lenPart = parts[2];
  if (start > 0) start -= 1;
  if (start < 0) start = 0;
  if (lenPart === void 0) return s.slice(start);
  const len = Math.max(0, Math.round(evaluateNumericExpr(lenPart.trim(), row)));
  return s.slice(start, start + len);
}
export {
  evaluateFormula
};
