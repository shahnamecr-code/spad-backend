import React from 'react';
import { Link } from 'react-router-dom';
import { adminRoot } from '../constants/defaultValues';
import UserLayout from '../layout/UserLayout';

const messages = {
  403: ['دسترسی محدود است', 'حساب شما مجوز مشاهدهٔ این بخش را ندارد.'],
  404: ['صفحه پیدا نشد', 'این آدرس در پنل مدیریت در دسترس نیست.'],
  500: ['خطا در نمایش صفحه', 'هنگام بارگذاری این بخش خطایی رخ داد.'],
};

export default function PanelError({ location, status = location?.state?.status || 500 }) {
  const [title, description] = messages[status] || messages[500];
  return (
    <UserLayout>
      <section className="spad-profile-hero spad-panel-status" dir="rtl" aria-labelledby="spad-panel-status">
        <p>{new Intl.NumberFormat('fa-IR', { useGrouping: false }).format(status)}</p>
        <h1 id="spad-panel-status">{title}</h1>
        <p>{description}</p>
        <Link className="btn btn-light" to={adminRoot}>بازگشت به داشبورد</Link>
      </section>
    </UserLayout>
  );
}
