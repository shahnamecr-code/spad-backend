import React, { useState } from 'react';
import axios from 'axios';
import { useSelector } from 'react-redux';
import { Link, useParams } from 'react-router-dom';
import { adminPathApi, adminRoot } from '../../constants/defaultValues';
import { useReport, Pagination, ReportState } from './settings/user-statistics';
import './valuation-activity.scss';

const path = adminRoot + '/valuation-activity';
const number = new Intl.NumberFormat('fa-IR');
const date = new Intl.DateTimeFormat('fa-IR', { timeZone: 'Asia/Tehran', dateStyle: 'medium' });
const time = new Intl.DateTimeFormat('fa-IR', { timeZone: 'Asia/Tehran', timeStyle: 'medium' });
const kinds = { apartment: 'آپارتمان', house: 'خانه ویلایی', land: 'زمین', shop: 'مغازه', office: 'دفتر اداری' };
const sources = { valuation: 'نرخ لحظه‌ای ملک', acceptance: 'پذیرش ملک', unknown: 'صفحه نامشخص' };
const stages = { postal: 'بررسی کدپستی', estimate: 'قیمت‌گذاری' };
const filters = [
  ['source', 'صفحه', sources],
  ['stage', 'مرحله', stages],
  ['status', 'نتیجه', { success: 'موفق', failed: 'ناموفق', cached: 'استفاده از پاسخ قبلی' }],
  ['kind', 'نوع ملک', kinds],
];
const counts = [
  ['users', 'کاربر یکتا', 'simple-icon-people'],
  ['postal', 'بررسی کدپستی', 'simple-icon-location-pin'],
  ['priced', 'قیمت‌گذاری موفق', 'simple-icon-graph'],
  ['failed', 'درخواست ناموفق', 'simple-icon-info'],
];
const money = value => value == null ? '—' : number.format(value) + ' تومان';
const choices = { yes: 'دارد', no: 'ندارد', new: 'نوساز', mid: 'میان‌سال', old: 'قدیمی', 1: 'یک', 2: 'دو', '3plus': 'سه یا بیشتر' };

function Result({ row }) {
  const ok = row.status_code === 200;
  const text = { 410: 'اعتبار استعلام تمام شده', 422: 'اطلاعات ناکافی یا نامعتبر', 429: 'محدودیت تعداد درخواست' };
  const result = row.details?.result;
  return <>
    <span className={'spad-users__status spad-users__status--' + (ok ? 'active' : 'inactive')}>
      {ok ? 'موفق' : 'ناموفق'}
    </span>
    {row.cached && <small>پاسخ ذخیره‌شده</small>}
    {result?.match_level === 'unmatched' && <small>شهر بدون پوشش</small>}
    {!ok && <small>{text[row.status_code] || 'خطای سرویس'} ({number.format(row.status_code)})</small>}
    {result?.estimated_total_toman != null && <strong>{money(result.estimated_total_toman)}</strong>}
  </>;
}

function Record({ row, selected }) {
  const [open, setOpen] = useState(false);
  const { mobile, postal_code: postal, location = {}, property = {}, result = {} } = row.details || {};
  const instant = new Date(row.at);
  const region = [...new Set([location.province, location.city, location.town, location.district, result.place_name].filter(Boolean))].join('، ');
  const info = [
    ['کاربری', kinds[row.kind]], ['متراژ', property.area_m2 && number.format(property.area_m2) + ' مترمربع'],
    ['اتاق', choices[property.rooms]], ['سن بنا', choices[property.age]], ['پارکینگ', choices[property.parking]],
    ['آسانسور', choices[property.elevator]], ['قیمت هر مترمربع', money(result.price_per_m2_toman)],
    ['حد پایین برآورد', money(result.range_low_toman)], ['حد بالای برآورد', money(result.range_high_toman)],
    ['تعداد نمونه‌های بازار', result.data_points == null ? null : number.format(result.data_points)],
  ];
  return <>
    <tr>
      <td><time dateTime={row.at}>{date.format(instant)}<small>{time.format(instant)}</small></time></td>
      <td><Link to={adminRoot + '/users/' + row.user_id}>{row.name || 'کاربر ' + number.format(row.user_id)}</Link>
        <small><bdi dir="ltr">{mobile || '—'}</bdi></small></td>
      <td>{stages[row.stage]}<small>{sources[row.source]}</small></td>
      <td>{region || '—'}<small>کدپستی <bdi dir="ltr">{postal || '—'}</bdi></small>
        {row.kind && <small>{kinds[row.kind]} · {property.area_m2 ? number.format(property.area_m2) + ' مترمربع' : '—'}</small>}
      </td>
      <td><Result row={row} /></td>
      <td><button className="spad-valuations__toggle" type="button" aria-expanded={open} aria-controls={'valuation-' + row.id} onClick={() => setOpen(!open)}>
        {open ? 'بستن' : 'جزئیات'} <i className={open ? 'simple-icon-arrow-up' : 'simple-icon-arrow-down'} aria-hidden="true" />
      </button></td>
    </tr>
    <tr id={'valuation-' + row.id} hidden={!open} className="spad-valuations__more">
      <td colSpan="6">
        {!row.details ? <p>خواندن اطلاعات این رویداد ممکن نشد.</p> : row.stage === 'estimate' ?
          <dl>{info.map(([key, value]) => <div key={key}><dt>{key}</dt><dd>{value || '—'}</dd></div>)}</dl> :
          <p>در این مرحله فقط کدپستی بررسی شده است. هر درخواست قیمت‌گذاری جداگانه ثبت می‌شود.</p>}
        <div className="spad-valuations__links">
          <Link to={adminRoot + '/users/' + row.user_id}>پرونده و بازدیدهای کاربر</Link>
          {!selected && <Link to={path + '/' + row.user_id}>همهٔ استعلام‌های این کاربر</Link>}
        </div>
      </td>
    </tr>
  </>;
}

function ContactExport({ filters, dirty, disabled }) {
  const [busy, setBusy] = useState('');
  const [message, setMessage] = useState('');
  const panel = React.useRef(null);
  React.useEffect(() => {
    panel.current?.scrollIntoView({ block: 'nearest' });
  }, []);
  const cancel = React.useMemo(() => axios.CancelToken.source(), []);
  React.useEffect(() => () => cancel.cancel(), [cancel]);

  const download = async format => {
    if (busy || disabled || dirty) return;
    setBusy(format);
    setMessage('');
    try {
      const response = await axios.post(adminPathApi + '/site-usage/valuations/export',
        { ...filters, format }, { responseType: 'blob', timeout: 60000, cancelToken: cancel.token });
      if (response.status === 204) {
        setMessage('با این فیلترها شماره‌ای با رضایت پیامکی معتبر پیدا نشد.');
        return;
      }
      const mime = format === 'csv' ? 'text/csv' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
      if (!response.data.size || !response.data.type.startsWith(mime)) throw new Error('Invalid contact file');
      const url = URL.createObjectURL(response.data);
      const link = document.createElement('a');
      link.href = url;
      link.download = 'spad-valuation-sms-' + new Date().toISOString().slice(0, 10) + '.' + format;
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.setTimeout(() => URL.revokeObjectURL(url), 30000);
      const count = Number(response.headers['x-contact-count']);
      setMessage(count > 0 ? 'فایل ' + number.format(count) + ' شمارهٔ یکتا آماده شد.' : 'فایل مخاطبان آماده شد.');
    } catch (failure) {
      if (axios.isCancel(failure)) return;
      setMessage(failure.response?.status === 429
        ? 'درخواست‌های زیادی ثبت شده است. یک دقیقه دیگر تلاش کنید.'
        : 'دریافت فایل ممکن نشد. دوباره تلاش کنید.');
    } finally {
      if (!cancel.token.reason) setBusy('');
    }
  };

  return <section ref={panel} className="spad-valuations__export" aria-labelledby="valuation-export-heading">
    <div>
      <h3 id="valuation-export-heading">مخاطبان پیامک تبلیغاتی</h3>
      <p>نام، نام خانوادگی و شمارهٔ همراه بدون تکرار از تمام صفحات نتایج فیلترشده.</p>
      <p>فقط شماره‌های فعلی با رضایت پیامکی معتبر در <Link to={adminRoot + '/customers'}>مخاطبان فروش</Link> در فایل می‌آیند. پیامکی ارسال نمی‌شود.</p>
    </div>
    <div className="spad-valuations__downloads">
      {['xlsx', 'csv'].map(format => <button key={format} type="button" disabled={!!busy || dirty || disabled}
        className={format === 'xlsx' ? 'spad-users__button' : 'spad-valuations__toggle'} onClick={() => download(format)}>
        <i className="simple-icon-cloud-download" aria-hidden="true" /> {format === 'xlsx' ? 'دانلود اکسل' : 'دانلود CSV'}
      </button>)}
    </div>
    <div role="status">{busy ? 'در حال تهیهٔ فایل…' : dirty ? 'ابتدا فیلترهای تغییرکرده را اعمال کنید.' : message}</div>
  </section>;
}

function Report({ userId }) {
  const [draft, setDraft] = useState({});
  const [applied, setApplied] = useState({});
  const [page, setPage] = useState(1);
  const [exportOpen, setExportOpen] = useState(false);
  const scope = userId ? { ...applied, user_id: userId } : applied;
  const params = new URLSearchParams({ ...scope, page });
  const dirty = Object.keys({ ...draft, ...applied }).some(key => (draft[key] || '') !== (applied[key] || ''));
  const { data, error, loading, reload } = useReport(adminPathApi + '/site-usage/valuations/search', params.toString(), 'post');
  const field = key => ({ value: draft[key] || '', onChange: e => setDraft({ ...draft, [key]: e.target.value }) });
  const apply = values => {
    setPage(1);
    setApplied(values);
  };
  return <>
    {userId && <Link className="spad-users__back" to={path}>بازگشت به همهٔ استعلام‌ها</Link>}
    <header className="spad-users__hero">
      <div>
        <h1>رصد استعلام قیمت ملک</h1>
        <p>{userId && 'کاربر ' + number.format(userId) + ' · '}سوابق {number.format(data?.retention_days || 90)} روز اخیر از زمان فعال‌سازی گزارش · به‌روزرسانی هر دقیقه</p>
      </div>
      <button type="button" className="spad-users__hero-action" onClick={reload} disabled={loading}>
        <i className="simple-icon-refresh" aria-hidden="true" /> به‌روزرسانی
      </button>
    </header>
    <div className="spad-users__metrics" aria-label="خلاصه نتایج فیلترشده">
      {counts.map(([key, title, icon]) => <div key={key}>
        <span className="spad-users__metric-icon"><i className={icon} aria-hidden="true" /></span>
        <div><span>{title}</span><strong>{!data || loading ? '—' : number.format(data.summary[key])}</strong></div>
      </div>)}
    </div>
    <section className="spad-users__panel" aria-busy={loading}>
      <div className="spad-users__section-head"><h2>تاریخچهٔ درخواست‌ها</h2>
        <div className="spad-valuations__actions">
          {data && !loading && <span aria-live="polite">{number.format(data.summary.total)} رویداد</span>}
          <button type="button" className="spad-valuations__toggle" aria-expanded={exportOpen}
            aria-controls="valuation-export" onClick={() => setExportOpen(!exportOpen)}>
            <i className="simple-icon-cloud-download" aria-hidden="true" /> استخراج شماره‌ها
          </button>
        </div>
      </div>
      <form className="spad-users__filters" onSubmit={e => { e.preventDefault(); apply(draft); }}>
        <label className="spad-users__search">نام کاربر، شماره همراه یا کدپستی
          <input type="search" autoComplete="off" maxLength={80} placeholder="نام یا شمارهٔ کامل را وارد کنید" {...field('q')} />
        </label>
        {filters.map(([key, label, options]) => <label key={key}>{label}
          <select {...field(key)}><option value="">همه</option>
            {Object.entries(options).map(([v, text]) => <option key={v} value={v}>{text}</option>)}
          </select>
        </label>)}
        <label>از تاریخ<input type="date" max={draft.to || undefined} {...field('from')} /></label>
        <label>تا تاریخ<input type="date" min={draft.from || undefined} {...field('to')} /></label>
        <button type="submit" className="spad-users__button">اعمال فیلتر</button>
        <button type="button" className="spad-valuations__toggle" onClick={() => { setDraft({}); apply({}); }}>پاک کردن</button>
      </form>
      <div id="valuation-export" hidden={!exportOpen}>
        {exportOpen && <ContactExport key={JSON.stringify(scope)} filters={scope} dirty={dirty}
          disabled={loading || !!error || !data?.summary.total} />}
      </div>
      {(loading || error) && <ReportState error={error} reload={reload} />}
      {!loading && data && <>
        {!data.items.length ? <p className="spad-users__feedback">استعلامی با این مشخصات ثبت نشده است.</p> :
          <div className="spad-users__table-scroll">
            <table className="spad-users__table" aria-label="استعلام‌های قیمت ملک">
              <thead><tr>{['زمان تهران', 'کاربر و همراه', 'مرحله و صفحه', 'مشخصات ملک', 'نتیجه', 'بررسی'].map(title => <th key={title} scope="col">{title}</th>)}</tr></thead>
              <tbody>{data.items.map(row => <Record key={row.id} row={row} selected={!!userId} />)}</tbody>
            </table>
          </div>}
        <Pagination page={data.page} pages={data.pages} onPage={setPage} />
      </>}
    </section>
  </>;
}

export default function ValuationActivity() {
  const user = useSelector(state => state.authUser.currentUser);
  const { userId } = useParams();
  return <div dir="rtl" className="spad-users spad-valuations">
    {!user ? <p role="status">در حال بارگذاری حساب مدیر…</p> :
      user.roles?.includes('Super Admin') ? <Report key={userId || 'all'} userId={userId} /> :
        <p role="alert">این گزارش فقط در دسترس مدیر اصلی اسپاد است.</p>}
  </div>;
}
