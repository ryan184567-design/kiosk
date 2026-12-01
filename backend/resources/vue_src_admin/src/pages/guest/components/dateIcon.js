/* *****************************************
File: dateIcon.js
Author: Callum
Date: 2026-12-01
Description: el-date-picker 的 prefix-icon 只收元件，這裡把 LineIcon 包成元件給它用。
***************************************** */
import { h } from 'vue';
import LineIcon from './LineIcon.vue';

const dateIcon = (name) => ({ render: () => h(LineIcon, { name }) });
// 空白行事曆（申請日期、預約日期）；有格點的行事曆（日期區間篩選）。
export const BLANK_DATE_ICON = dateIcon('calendar-blank');
export const GRID_DATE_ICON = dateIcon('calendar-grid');
