import React, { useEffect, useState } from "react";
import axios from "axios";
import { Button, Card, CardBody } from "reactstrap";
import { Form, Formik } from "formik";
import CustomAttribute from "../../../components/CustomAttribute";
import { adminPathApi } from "../../../constants/defaultValues";
import { NotificationManager } from "../../../components/common/react-notifications";

const Subs = ({ subs, group, init }) => {
  const save = (values) => {
    return axios
      .post(`${adminPathApi}/settings/${group}`, values)
      .then((res) => res.data)
      .then((data) => {
        if (data.status) {
          NotificationManager.success(
            data.message,
            null,
            1000,
            null,
            null,
            "filled"
          );
        } else {
          NotificationManager.error(
            data.message,
            null,
            1000,
            null,
            null,
            "filled"
          );
        }
      })
      .catch(() => {
        NotificationManager.error(
          "خطایی در ارسال اطلاعات رخ داده است",
          null,
          1000,
          null,
          null,
          "filled"
        );
      });
  };

  return (
    <Formik enableReinitialize initialValues={init} onSubmit={save}>
      {({
        errors,
        touched,
        setFieldValue,
        setFieldTouched,
        values,
        getFieldMeta,
        isSubmitting,
      }) => (
        <Form>
          {subs.map((sub, i) => {
            return (
              <CustomAttribute
                key={i}
                attribute={sub}
                errors={errors}
                touched={touched}
                setFieldValue={setFieldValue}
                setFieldTouched={setFieldTouched}
                values={values}
                getFieldMeta={getFieldMeta}
              />
            );
          })}
          <Button type="submit" color="primary" disabled={isSubmitting}>
            ذخیره تنظیمات
          </Button>
        </Form>
      )}
    </Formik>
  );
};

function useSettings(path) {
  const [attempt, setAttempt] = useState(0);
  const [result, setResult] = useState({ path: null });
  useEffect(() => {
    if (!path) return undefined;
    let active = true;
    setResult({ path });
    axios.get(`${adminPathApi}/settings/${path}`, { timeout: 15000 })
      .then(({ data }) => { if (active) setResult({ path, data: data || {} }); })
      .catch(() => { if (active) setResult({ path, error: true }); });
    return () => { active = false; };
  }, [path, attempt]);

  return { ...(result.path === path ? result : {}), retry: () => setAttempt((value) => value + 1) };
}

function SettingsFeedback({ error, retry }) {
  return error ? (
    <div role="alert">
      <p>دریافت تنظیمات ممکن نشد.</p>
      <Button type="button" onClick={retry}>تلاش دوباره</Button>
    </div>
  ) : <p role="status">در حال بارگذاری تنظیمات…</p>;
}

function SettingsGroup({ group, fields }) {
  const result = useSettings(group);
  return result.data
    ? <Subs subs={fields} group={group} init={result.data} />
    : <SettingsFeedback {...result} />;
}

export default function Settings() {
  const [selection, setSelection] = useState(null);
  const result = useSettings("all-setting-tabs");
  if (!result.data) return <SettingsFeedback {...result} />;

  const groups = Object.keys(result.data);
  const active = groups.includes(selection) ? selection : groups[0];

  return (
    <section aria-labelledby="spad-main-settings">
      <header className="spad-profile-hero">
        <h1 id="spad-main-settings">تنظیمات عمومی سایت</h1>
      </header>
      {active ? <Card><CardBody>
        <div className="spad-settings-tabs" role="group" aria-label="گروه‌های تنظیمات">
          {groups.map((group) => (
            <button type="button" key={group} aria-pressed={active === group}
              className={`btn ${active === group ? "btn-primary" : "btn-light"}`}
              onClick={() => setSelection(group)}>
              {result.data[group].name}
            </button>
          ))}
        </div>
        <SettingsGroup key={active} group={active} fields={result.data[active].subs || []} />
      </CardBody></Card> : <p role="status">گروه تنظیماتی برای این حساب تعریف نشده است.</p>}
    </section>
  );
}
