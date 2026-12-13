import React, { useEffect, useState } from 'react';
import { useSelector } from 'react-redux';
import { Link } from 'react-router-dom';
import axios from 'axios';
import { adminPathApi, adminRoot } from '../../constants/defaultValues';
import './settings/user-statistics.scss';
import './valuation-pricing.scss';

const url = adminPathApi + '/valuation-pricing';
const format = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 });
const time = new Intl.DateTimeFormat('fa-IR', { timeZone: 'Asia/Tehran', dateStyle: 'medium', timeStyle: 'short' });
const normalize = value => value.trim()
  .replace(/[۰-۹]/g, digit => '۰۱۲۳۴۵۶۷۸۹'.indexOf(digit))
  .replace(/[٠-٩]/g, digit => '٠١٢٣٤٥٦٧٨٩'.indexOf(digit))
  .replace(/٫/g, '.');

function PricingForm() {
  const [settings, setSettings] = useState(null);
  const [draft, setDraft] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [saved, setSaved] = useState(false);
  const [reload, setReload] = useState(0);
  const value = normalize(draft);
  const valid = /^[0-9]{1,3}(?:\.[0-9]{1,2})?$/.test(value);

  useEffect(() => {
    let active = true;
    setError('');
    axios.get(url, { timeout: 15000 }).then(({ data }) => {
      if (!active) return;
      setSettings(data.data);
      setDraft(format.format(data.data.percent));
    }).catch(() => { if (active) setError('دریافت تنظیم فعلی ممکن نشد.'); });
    return () => { active = false; };
  }, [reload]);

  const edit = text => {
    setDraft(text);
    setSaved(false);
    setError('');
  };
  const submit = async e => {
    e.preventDefault();
    if (busy || !valid || Number(value) === settings.percent) return;
    setBusy(true);
    setSaved(false);
    setError('');
    try {
      const { data } = await axios.post(url, { percent: value, revision: settings.revision }, { timeout: 15000 });
      setSettings(data.data);
      setDraft(format.format(data.data.percent));
      setSaved(true);
    } catch (failure) {
      const status = failure.response?.status;
      if (status === 409) {
        setSettings(null);
        setError('مدیر دیگری تنظیمات را تغییر داده است. مقدار فعلی را دوباره دریافت کنید.');
      } else {
        setError(status === 403 ? 'به تنظیم قیمت دسترسی ندارید.' : 'ذخیرهٔ درصد تأیید نشد. دوباره تلاش کنید.');
      }
    } finally { setBusy(false); }
  };

  if (!settings) return <div className="spad-users__feedback" role="status">
    {error || 'در حال دریافت تنظیم قیمت…'}
    {error && <button className="spad-users__button" onClick={() => setReload(n => n + 1)}>دریافت مجدد</button>}
  </div>;

  return <section className="spad-users__panel spad-pricing__panel">
    <form onSubmit={submit}>
      <label htmlFor="valuation-percent">درصد افزایش قیمت</label>
      <div className="spad-pricing__field">
        <input id="valuation-percent" dir="ltr" type="text" inputMode="decimal" autoComplete="off"
          disabled={busy} value={draft} aria-invalid={!valid} aria-describedby="valuation-help"
          onChange={event => edit(event.target.value)} />
        <span aria-hidden="true">٪</span>
      </div>
      <p id="valuation-help" className={valid ? '' : 'spad-pricing__error'}>
        عددی بین ۰ تا ۹۹۹٫۹۹ با حداکثر دو رقم اعشار وارد کنید. برای لغو افزایش، صفر را ذخیره کنید.
      </p>
      <div className="spad-pricing__actions">
        <button type="submit" className="spad-users__button" disabled={busy || !valid || Number(value) === settings.percent}>
          {busy ? 'در حال ذخیره…' : 'ذخیره درصد'}
        </button>
        <button type="button" className="spad-pricing__reset" disabled={busy} onClick={() => edit('۰')}>تنظیم روی صفر</button>
      </div>
      {error && <p role="alert" className="spad-pricing__error">{error}</p>}
      {saved && <p role="status" className="spad-pricing__success">تنظیم جدید برای استعلام‌های بعدی ذخیره شد.</p>}
    </form>
    <aside>
      <h2>درصد فعلی</h2>
      <strong><bdi>{format.format(settings.percent)}٪</bdi></strong>
      {settings.updated_at && <small>آخرین تغییر در {time.format(new Date(settings.updated_at))}</small>}
      <p>درصد جدید جایگزین درصد قبلی می‌شود. اسپاد آن را یک‌بار به برآورد پایهٔ فروش اضافه می‌کند.</p>
      <p>این تغییر از استعلام بعدی و هنگام به‌روزرسانی پرتفوی اعمال می‌شود. قیمت‌های قبلی، اجاره و نرخ عمومی محله‌ها تغییر نمی‌کنند.</p>
    </aside>
  </section>;
}

export default function ValuationPricing() {
  const user = useSelector(state => state.authUser.currentUser);
  if (!user) return <p role="status">در حال بارگذاری حساب مدیر…</p>;
  if (!user.roles?.includes('Super Admin')) return <p role="alert">فقط مدیر اصلی می‌تواند قیمت پیشنهادی را تنظیم کند.</p>;
  return <div dir="rtl" className="spad-users spad-pricing">
    <header className="spad-users__hero">
      <div>
        <h1>تنظیم قیمت پیشنهادی ملک</h1>
        <p>درصد افزایش را برای برآورد فروش تعیین کنید. کاربر فقط قیمت پیشنهادی نهایی را می‌بیند.</p>
      </div>
      <Link to={adminRoot + '/valuation-activity'} className="spad-users__hero-action">رصد استعلام‌ها</Link>
    </header>
    <PricingForm />
  </div>;
}
