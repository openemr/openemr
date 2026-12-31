/**
 * patient_data_view_model.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2016 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

function encounter_data(id,date,category)
{
    var self=this;
    self.id=ko.observable(id);
    self.date=ko.observable(date);
    self.category=ko.observable(category);
    return this;
}

function patient_data_view_model(pname,pid,pubpid,str_dob,hasPicture)
{
    var self=this;
    self.pname=ko.observable(pname);
    self.pid=ko.observable(pid);
    self.pubpid=ko.observable(pubpid);
    self.str_dob=ko.observable(str_dob);
    self.patient_picture=ko.computed(function(){
      if (hasPicture === false) {
          return patient_picture_default_url;
      }
      return webroot_url + '/controller.php' +
             '?controller=document&action=retrieve' +
             '&patient_id=' + encodeURIComponent(pid) +
             '&document_id=-1' +
             '&as_file=false' +
             '&original_file=true' +
             '&disable_exit=false' +
             '&show_original=true' +
             '&context=patient_picture';
    }, self);

    self.encounterArray=ko.observableArray();
    self.selectedEncounterID=ko.observable();
    self.selectedEncounter=ko.observable();
    self.selectedEncounterID.extend({notify: 'always'});
    self.selectedEncounterID.subscribe(function(newVal)
    {
       for(var encIdx=0;encIdx<self.encounterArray().length;encIdx++)
       {
           var curEnc=self.encounterArray()[encIdx];
           if(curEnc.id()==newVal)
           {

               self.selectedEncounter(curEnc);
               return;
           }
       }
       // No valid encounter ID found, so clear selected encounter;
       self.selectedEncounter(null);
    });

    // The parts of the line under the name (ID, sex, DOB, age), built on the server so every
    // page that sets the patient shows the same ones. The theme draws the bullets.
    self.infoParts = ko.observableArray([]);
    // Counts the requests, so a slow earlier answer can't overwrite a newer one.
    let latestInfoRequest = 0;
    // Badges for the patient's flags, beside the name; reloaded with the info line, and by the
    // Patient Flags card after a change.
    self.flagBadges = ko.observableArray([]);
    let latestFlagsRequest = 0;
    self.loadFlags = function () {
        const request = ++latestFlagsRequest;
        const show = (badges) => {
            if (request === latestFlagsRequest) {
                self.flagBadges(badges);
            }
        };
        top.restoreSession();
        fetch(webroot_url + '/library/ajax/set_pt.php?' + new URLSearchParams({csrf_token_form: top.csrf_token_js}), {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({mode: 'patient_flag_badges', pid: self.pid()})
        })
            .then((response) => response.ok ? response.json() : {badges: []})
            .then((body) => show(body.badges || []))
            .catch(() => show([]));
    };
    self.loadInfo = function () {
        self.loadFlags();
        const request = ++latestInfoRequest;
        const show = (parts) => {
            if (request === latestInfoRequest) {
                self.infoParts(parts);
            }
        };
        top.restoreSession();
        fetch(webroot_url + '/library/ajax/set_pt.php?' + new URLSearchParams({csrf_token_form: top.csrf_token_js}), {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({mode: 'patient_bar_info', pid: self.pid()})
        })
            .then((response) => response.ok ? response.json() : {parts: []})
            .then((body) => show(body.parts || []))
            .catch(() => show([]));
    };
    self.loadInfo();
    return this;
}
