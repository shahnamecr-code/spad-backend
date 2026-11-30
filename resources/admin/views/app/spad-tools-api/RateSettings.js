import React, { useEffect, useState } from "react";
import axios from "axios";
import { adminPathApi } from "../../../constants/defaultValues";

const endpoint = adminPathApi + "/spad-tools-rates";
const categories = {
  materials: "مصالح", steel: "آهن‌آلات", labor: "دستمزد", design: "طراحی",
  supervision: "نظارت", tax: "مالیات", insurance: "بیمه", energy: "انرژی",
  services: "خدمات", regional: "ضرایب منطقه‌ای", annual: "ضرایب سالانه",
};
const fields = [
  ["code", "شناسهٔ نرخ", "text", 64],
  ["label", "نام نرخ", "text", 120],
  ["value", "مقدار", "text", 19],
  ["unit", "واحد", "text", 80],
  ["source", "مرجع و محدودهٔ اعتبار", "text", 250],
  ["valid_from", "شروع اعتبار (میلادی)", "date"],
  ["valid_until", "پایان اعتبار (میلادی)", "date"],
];

export default function RateSettings() {
  const [data, setData] = useState(null);
  const [page, setPage] = useState(1);
  const [reload, setReload] = useState(0);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");

  useEffect(() => {
    const controller = new AbortController();
    axios.get(endpoint, { params: { page }, signal: controller.signal, timeout: 10000 })
      .then(response => setData(response.data.data))
      .catch(() => {
        if (!controller.signal.aborted) setMessage("فهرست نرخ‌ها دریافت نشد.");
      });
    return () => controller.abort();
  }, [page, reload]);

  async function add(event) {
    event.preventDefault();
    const form = event.currentTarget;
    setBusy(true);
    setMessage("");
    try {
      await axios.post(endpoint, Object.fromEntries(new FormData(form)), { timeout: 10000 });
      form.reset();
      setPage(1);
      setReload(previous => previous + 1);
      setMessage("نسخهٔ نرخ ثبت شد.");
    } catch (failure) {
      setMessage(Object.values(failure.response?.data?.errors || {}).flat().join(" ") || "ثبت نرخ انجام نشد.");
    } finally {
      setBusy(false);
    }
  }

  return <section className="spad-ai-admin-card">
    <h2>نرخ‌ها و تعرفه‌ها</h2>
    <form onSubmit={add}>
      <label>گروه نرخ<select name="category" required>{Object.entries(categories).map(([key, label]) =>
        <option key={key} value={key}>{label}</option>)}</select></label>
      {fields.map(([key, label, type, maxLength]) => <label key={key}>{label}
        <input name={key} type={type} maxLength={maxLength} required
          pattern={key === "code" ? "[a-z][a-z0-9\\-]*" : key === "value" ? "[0-9]{1,12}(\\.[0-9]{1,6})?" : undefined} />
      </label>)}
      <p>برای برآورد هزینهٔ برق، شناسهٔ <bdi>electricity-effective</bdi> و واحد «تومان/کیلووات‌ساعت» را ثبت کنید.</p>
      <button type="submit" disabled={busy}>ثبت نسخهٔ نرخ</button>
    </form>
    <p role="status">{message}</p>
    {data && <>
      <ul>{data.data.map(rate => <li key={rate.id}>
        {rate.label}، {rate.value} {rate.unit}، {rate.source}، از <bdi>{rate.valid_from}</bdi> تا <bdi>{rate.valid_until}</bdi>، <bdi>{rate.code}</bdi>
      </li>)}</ul>
      <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>صفحهٔ قبل</button>
      <button type="button" disabled={page >= data.last_page} onClick={() => setPage(page + 1)}>صفحهٔ بعد</button>
    </>}
  </section>;
}
