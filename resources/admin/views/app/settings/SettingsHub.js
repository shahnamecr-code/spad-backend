import React from 'react';
import { useIntl } from 'react-intl';
import { useSelector } from 'react-redux';
import { Link } from 'react-router-dom';
import { adminRoot } from '../../../constants/defaultValues';
import { adminDestinations, adminLabel, adminSections } from '../../../containers/navs/adminNavigation';

const embeddedSettings = new Set([
  'material-prices', 'mortgage', 'building-management', 'top-builders',
  'property-auctions', 'home-services', 'web-services', 'ai-assistant',
]);

export default function SettingsHub() {
  const intl = useIntl();
  const currentUser = useSelector(({ authUser }) => authUser.currentUser);
  const links = adminDestinations(adminSections(currentUser)).filter(({ item, parents }) =>
    item.to !== `${adminRoot}/settings` && (
      item.icon === 'simple-icon-settings' ||
      ['settings', 'advertisement-settings'].includes(parents[0]?.id) ||
      embeddedSettings.has(parents[0]?.id || item.id)
    )
  );

  return (
    <section aria-labelledby="settings-hub-title">
      <header className="spad-profile-hero">
        <h1 id="settings-hub-title">مرکز تنظیمات</h1>
        <p>تنظیمات سایت، خدمات و ماژول‌های پنل براساس دسترسی شما</p>
      </header>
      <div className="spad-settings-grid">
        {links.map(({ item, parents, key }) => (
          <Link className="spad-settings-link" key={key} to={item.to}>
            <i className={item.icon || 'simple-icon-settings'} aria-hidden="true" />
            <span>{parents[0] && <small>{adminLabel(intl, parents[0])}</small>}{adminLabel(intl, item)}</span>
            <i className="simple-icon-arrow-left" aria-hidden="true" />
          </Link>
        ))}
      </div>
    </section>
  );
}
