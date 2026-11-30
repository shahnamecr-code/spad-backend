import React, { useEffect, useState } from "react";
import axios from "axios";
import { adminPathApi } from "../../../constants/defaultValues";
import "../ai-assistant/assistant-settings.scss";

const endpoint = adminPathApi + "/spad-tools-api";

export default function SpadToolsApiSettings() {
  const [state, setState] = useState(null);
  const [source, setSource] = useState("shared");
  const [key, setKey] = useState("");
  const [code, setCode] = useState("");
  const [issuedCode, setIssuedCode] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function update(method, path = "", payload) {
    setBusy(true);
    setError("");
    setIssuedCode("");
    try {
      const response = await axios({ method, url: endpoint + path, data: payload, timeout: 30000 });
      const { activation_code: issued, ...current } = response.data.data;
      setState(current);
      setSource(current.source);
      setKey("");
      setCode("");
      setIssuedCode(issued || "");
    } catch (failure) {
      setError(failure.response?.data?.message || "ارتباط با تنظیمات ابزارخانه برقرار نشد.");
    } finally {
      setBusy(false);
    }
  }

  useEffect(() => { update("get"); }, []);

  return <div className="spad-ai-admin" dir="rtl">
    <header className="spad-ai-admin-hero">
      <div><h1>تنظیمات API ابزارخانه اسپاد</h1><p>اتصال OpenAI، تأیید دسترسی به مدل‌ها و فعال‌سازی دستی ابزارهای وابسته.</p></div>
      <button type="button" disabled={busy} onClick={() => update("get")}>به‌روزرسانی وضعیت</button>
    </header>
    {error && <div className="spad-ai-admin-alert" role="alert">{error}</div>}
    {state && <>
      <div className="spad-ai-admin-grid">
        <form className="spad-ai-admin-card" onSubmit={event => {
          event.preventDefault();
          update("put", "", { source, ...(source === "dedicated" && key ? { api_key: key } : {}) });
        }}>
          <h2>اتصال OpenAI</h2>
          <label>منبع کلید<select value={source} disabled={busy} onChange={event => setSource(event.target.value)}>
            <option value="shared">استفاده از کلید دستیار هوشمند</option>
            <option value="dedicated">کلید اختصاصی ابزارخانه</option>
          </select></label>
          {source === "dedicated" && <label>کلید API<input type="password" autoComplete="new-password" value={key} disabled={busy}
            required={state.source !== "dedicated"} minLength={20} maxLength={300} dir="ltr"
            placeholder={state.source === "dedicated" ? "برای حفظ کلید فعلی خالی بگذارید" : ""}
            onChange={event => setKey(event.target.value)} /></label>}
          <footer className="spad-ai-admin-actions"><button type="submit" disabled={busy}>ذخیرهٔ اتصال</button></footer>
        </form>
        <section className="spad-ai-admin-card">
          <h2>تأیید دسترسی</h2>
          <dl><dt>مدل متن</dt><dd dir="ltr">{state.text_model}</dd><dt>مدل تصویر</dt><dd dir="ltr">{state.image_model}</dd></dl>
          <p role="status">{state.active ? "ابزارهای OpenAI فعال‌اند." : state.verified ? "اتصال تأیید شده است. فعال‌سازی دستی لازم است." : "اتصال تأیید نشده است."}</p>
          <footer className="spad-ai-admin-actions">
            <button type="button" disabled={busy || !state.key_configured} onClick={() => update("post", "/verify")}>بررسی کلید و دسترسی مدل‌ها</button>
            {state.active && <button type="button" disabled={busy} onClick={() => update("post", "/deactivate")}>غیرفعال‌سازی</button>}
          </footer>
        </section>
        {state.verified && !state.active && <form className="spad-ai-admin-card" onSubmit={event => {
          event.preventDefault();
          update("post", "/activate", { activation_code: code.trim() });
        }}>
          <h2>فعال‌سازی دستی</h2>
          {issuedCode && <p className="spad-ai-admin-ok">کد یک‌بارمصرف (۳۰ دقیقه اعتبار) <strong dir="ltr">{issuedCode}</strong></p>}
          <label>کد فعال‌سازی<input dir="ltr" type="password" autoComplete="off" required minLength={16} maxLength={16} value={code}
            disabled={busy || !state.activation_expires_at} onChange={event => setCode(event.target.value)} /></label>
          <footer className="spad-ai-admin-actions"><button type="submit" disabled={busy || !state.activation_expires_at}>فعال‌کردن ابزارها</button></footer>
        </form>}
      </div>
    </>}
    {!state && busy && <p role="status">در حال دریافت تنظیمات…</p>}
  </div>;
}
