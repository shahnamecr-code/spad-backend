import React, {Suspense} from 'react';
import {Redirect, Route, Switch} from 'react-router-dom';
import SidebarList from './Sidebar/Sidebar-list';
import SettingsHub from './SettingsHub';

// import { ProtectedRoute, UserRole } from '../../helpers/authHelper';
const Setting = React.lazy(() =>
  import(/* webpackChunkName: "settings-setting" */ './setting')
);
const Sidebar = React.lazy(() =>
  import(/* webpackChunkName: "provinces" */ './Sidebar/Sidebar')
);


const SmsSettings = React.lazy(() => import(/* webpackChunkName: "spad-sms-settings" */ './sms'));
const SmsSendCenter = React.lazy(() => import(/* webpackChunkName: "spad-sms-send" */ './sms-send'));

const Settings = ({match}) => {
  return (
    <Suspense fallback={<div className="loading"/>}>
      <Switch>
        <Route exact path={match.url} component={SettingsHub} />
        <Route exact path={`${match.url}/sms`} render={props => <SmsSettings {...props} />} />
        <Route exact path={`${match.url}/sms/send`} render={props => <SmsSendCenter {...props} />} />
        <Route
          path={`${match.url}/main`}
          render={(props) => <Setting {...props} />}
        />
        {['cities', 'regions', 'provinces'].map((section) => (
          <Route key={section} path={`${match.url}/${section}`} render={({ location }) => (
            <Redirect to={{ ...location, pathname: location.pathname.replace('/settings/', '/location/') }} />
          )} />
        ))}
        <Route
          path={`${match.url}/sidebar-list`}
          render={(props) => <SidebarList {...props}/>}
        />
        <Route
          path={`${match.url}/sidebar-post`}
          render={(props) => <Sidebar {...props}/>}
        />
        <Route exact path={`${match.url}/user-statistics/:userId?`} render={({ match: legacy, location }) => (
          <Redirect to={{ ...location, pathname: `${match.url.replace(/\/settings$/, '')}/users${legacy.params.userId ? '/' + legacy.params.userId : ''}` }} />
        )} />
        <Redirect to="/error"/>
      </Switch>
    </Suspense>
  );
};

export default Settings;
